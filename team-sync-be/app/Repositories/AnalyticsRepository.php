<?php

namespace App\Repositories;

use App\Constants\CacheConstants;
use App\Enums\JobStatus;
use App\Enums\PayrollStatus;
use App\Enums\ProjectStatus;
use App\Interfaces\AnalyticsRepositoryInterface;
use App\Models\Company;
use App\Models\HolidayCalendar;
use App\Models\LeaveEntitlement;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Support\AttendanceHelper;
use App\Support\SqlCompat;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AnalyticsRepository implements AnalyticsRepositoryInterface
{
    public function getExecutiveSummary(string $period, ?string $department, ?int $teamId): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = 'analytics_executive_summary_'.md5(json_encode([$period, $department, $teamId])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department, $teamId) {
            $start = $parsed['start'];
            $end = $parsed['end'];
            $months = $parsed['months'];

            // Calculate previous period for comparison
            $prevStart = $start->copy()->subMonths($months);
            $prevEnd = $start->copy()->subDay();

            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, $teamId);

            $employeeKpis = $this->getEmployeeKpis($filteredEmployeeIds, $start, $prevStart);
            $attendanceKpis = $this->getAttendanceKpis($filteredEmployeeIds, $start, $end, $prevStart, $prevEnd);
            $salaryKpis = $this->getSalaryKpis($filteredEmployeeIds, $start, $end, $prevStart, $prevEnd);
            $projectKpis = $this->getProjectKpis($filteredEmployeeIds);
            $leaveKpis = $this->getLeaveKpis($filteredEmployeeIds, $employeeKpis['total_employees'], $start, $end);
            $trendData = $this->getTrendData($filteredEmployeeIds, $start, $end);
            $teamPerformance = $this->getTeamPerformanceData($start, $end, $department, $teamId);

            return [
                'period' => [
                    'start' => $start->toDateString(),
                    'end' => $end->toDateString(),
                    'label' => $parsed['label'],
                ],
                'kpis' => [
                    'total_employees' => $employeeKpis['total_employees'],
                    'employee_growth' => $employeeKpis['employee_change'],
                    'attendance_rate' => $attendanceKpis['attendance_rate'],
                    'attendance_rate_change' => $attendanceKpis['attendance_change'],
                    'average_salary' => $salaryKpis['average_salary'],
                    'salary_change' => $salaryKpis['payroll_cost_change'],
                    'active_projects' => $projectKpis['active_projects'],
                    'task_completion_rate' => $attendanceKpis['attendance_rate'], // Using attendance as proxy or keep previous
                    'on_leave_today' => $leaveKpis['on_leave_today'],
                    'leave_utilization' => $leaveKpis['leave_utilization'],
                ],
                'attendance_vs_deduction_trend' => $trendData['attendance_vs_deduction_trend'],
                'monthly_hr_cost' => $trendData['monthly_hr_cost'],
                'team_performance' => $teamPerformance,
            ];
        });
    }

    public function getWorkforceAnalytics(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'workforce_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            return $this->computeWorkforceAnalytics($parsed['start'], $parsed['end'], $parsed['label'], $department);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function computeWorkforceAnalytics(Carbon $start, Carbon $end, string $label, ?string $department): array
    {
        /** @var array<int, int> $filteredEmployeeIds */
        $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);

        return [
            'period' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'label' => $label],
            'headcount_trend' => $this->getHeadcountTrend($start, $end, $department),
            ...$this->getWorkforceDemographics($filteredEmployeeIds),
            ...$this->getWorkforceDistributions($filteredEmployeeIds),
        ];
    }

    /**
     * @param  array<int, int>  $filteredEmployeeIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function getWorkforceDemographics(array $filteredEmployeeIds): array
    {
        // ── Gender Distribution ─────────────────────────────────────────
        $genderDistribution = DB::table('staff_member_profiles')
            ->whereIn('id', $filteredEmployeeIds)
            ->whereNotNull('gender')
            ->selectRaw('gender, COUNT(*) as count')
            ->groupBy('gender')
            ->get()
            ->map(fn ($r) => ['gender' => $r->gender, 'count' => (int) $r->count])
            ->values()->all();

        // ── Employment Type Breakdown ────────────────────────────────────
        $employmentTypes = DB::table('job_information')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereNotNull('employment_type')
            ->selectRaw('employment_type, COUNT(*) as count')
            ->groupBy('employment_type')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => ['type' => $r->employment_type, 'count' => (int) $r->count])
            ->values()->all();

        // ── Work Location Distribution ──────────────────────────────────
        $workLocations = DB::table('job_information')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereNotNull('work_location')
            ->selectRaw('work_location, COUNT(*) as count')
            ->groupBy('work_location')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => ['location' => $r->work_location, 'count' => (int) $r->count])
            ->values()->all();

        // ── Department Headcount ─────────────────────────────────────────
        $departmentHeadcount = DB::table('teams')
            ->join('team_members', function ($join) {
                $join->on('team_members.team_id', '=', 'teams.id')->whereNull('team_members.left_at');
            })
            ->whereIn('team_members.staff_member_id', $filteredEmployeeIds)
            ->whereNotNull('teams.department')
            ->selectRaw('teams.department, COUNT(DISTINCT team_members.staff_member_id) as count')
            ->groupBy('teams.department')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => ['department' => $r->department, 'count' => (int) $r->count])
            ->values()->all();

        return [
            'gender_distribution' => $genderDistribution,
            'employment_types' => $employmentTypes,
            'work_locations' => $workLocations,
            'department_headcount' => $departmentHeadcount,
        ];
    }

    /**
     * @param  array<int, int>  $filteredEmployeeIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function getWorkforceDistributions(array $filteredEmployeeIds): array
    {
        // ── PTKP Status Distribution (replaces dropped skill_level column) ─
        // skill_level was removed from job_information in the April 2026 refactor.
        // ptkp_status is the relevant tax-identity classification stored in staff_member_profiles.
        $skillLevels = DB::table('staff_member_profiles')
            ->whereIn('id', $filteredEmployeeIds)
            ->whereNotNull('ptkp_status')
            ->selectRaw('ptkp_status as skill_level, COUNT(*) as count')
            ->groupBy('ptkp_status')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($r) => ['level' => $r->skill_level, 'count' => (int) $r->count])
            ->values()->all();

        // ── Age Distribution ────────────────────────────────────────────
        $todayLiteral = "'".Carbon::today()->toDateString()."'";
        $ageYears = SqlCompat::yearDiffExpression('date_of_birth', $todayLiteral);
        $tenureMonths = SqlCompat::monthDiffExpression('start_date', $todayLiteral);
        $tenureYears = SqlCompat::yearDiffExpression('start_date', $todayLiteral);

        $ageDistribution = DB::table('staff_member_profiles')
            ->whereIn('id', $filteredEmployeeIds)
            ->whereNotNull('date_of_birth')
            ->selectRaw("
                    CASE
                        WHEN {$ageYears} < 25 THEN '<25'
                        WHEN {$ageYears} BETWEEN 25 AND 30 THEN '25-30'
                        WHEN {$ageYears} BETWEEN 31 AND 35 THEN '31-35'
                        WHEN {$ageYears} BETWEEN 36 AND 40 THEN '36-40'
                        WHEN {$ageYears} BETWEEN 41 AND 50 THEN '41-50'
                        ELSE '50+'
                    END as age_range,
                    COUNT(*) as count
                ")
            ->groupBy('age_range')
            ->orderByRaw("CASE age_range WHEN '<25' THEN 1 WHEN '25-30' THEN 2 WHEN '31-35' THEN 3 WHEN '36-40' THEN 4 WHEN '41-50' THEN 5 WHEN '50+' THEN 6 ELSE 7 END")
            ->get()
            ->map(fn ($r) => ['range' => $r->age_range, 'count' => (int) $r->count])
            ->values()->all();

        // ── Tenure Distribution ─────────────────────────────────────────
        $tenureDistribution = DB::table('job_information')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereNotNull('start_date')
            ->selectRaw("
                    CASE
                        WHEN {$tenureMonths} < 6 THEN '<6 months'
                        WHEN {$tenureMonths} BETWEEN 6 AND 12 THEN '6-12 months'
                        WHEN {$tenureYears} BETWEEN 1 AND 2 THEN '1-2 years'
                        WHEN {$tenureYears} BETWEEN 3 AND 5 THEN '3-5 years'
                        ELSE '5+ years'
                    END as tenure_range,
                    COUNT(*) as count
                ")
            ->groupBy('tenure_range')
            ->orderByRaw("CASE tenure_range WHEN '<6 months' THEN 1 WHEN '6-12 months' THEN 2 WHEN '1-2 years' THEN 3 WHEN '3-5 years' THEN 4 WHEN '5+ years' THEN 5 ELSE 6 END")
            ->get()
            ->map(fn ($r) => ['range' => $r->tenure_range, 'count' => (int) $r->count])
            ->values()->all();

        return [
            'skill_levels' => $skillLevels,
            'age_distribution' => $ageDistribution,
            'tenure_distribution' => $tenureDistribution,
        ];
    }

    /**
     * @return array<int, array{month: string, count: int}>
     */
    private function getHeadcountTrend(Carbon $start, Carbon $end, ?string $department): array
    {
        $headcountTrend = [];
        $cursor = $start->copy()->startOfMonth();
        while ($cursor->lte($end)) {
            $monthEnd = $cursor->copy()->endOfMonth();
            $count = DB::table('staff_member_profiles')
                ->where('created_at', '<=', $monthEnd)
                ->where(function ($q) use ($monthEnd) {
                    $q->whereNull('deleted_at')->orWhere('deleted_at', '>', $monthEnd);
                })
                ->when($department, function ($q) use ($department) {
                    $q->join('job_information as ji', 'ji.staff_member_id', '=', 'staff_member_profiles.id')
                        ->join('teams as t', 't.id', '=', 'ji.team_id')
                        ->where('t.department', $department);
                })
                ->count(DB::raw('DISTINCT staff_member_profiles.id'));

            $headcountTrend[] = [
                'month' => $cursor->format('M Y'),
                'count' => $count,
            ];
            $cursor->addMonth();
        }

        return $headcountTrend;
    }

    public function getAttendanceAnalytics(string $period, ?string $department, ?int $teamId): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'attendance_'.md5(json_encode([$period, $department, $teamId])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department, $teamId) {
            return $this->computeAttendanceAnalytics($parsed['start'], $parsed['end'], $parsed['label'], $department, $teamId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function computeAttendanceAnalytics(Carbon $start, Carbon $end, string $label, ?string $department, ?int $teamId): array
    {
        /** @var array<int, int> $filteredEmployeeIds */
        $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, $teamId);
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        return [
            'period' => [
                'start' => $startDate,
                'end' => $endDate,
                'label' => $label,
            ],
            ...$this->getAttendanceRateAndStatus($filteredEmployeeIds, $startDate, $endDate),
            ...$this->getAttendanceComplianceMetrics($filteredEmployeeIds, $startDate, $endDate),
        ];
    }

    /**
     * @param  array<int, int>  $filteredEmployeeIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function getAttendanceRateAndStatus(array $filteredEmployeeIds, string $startDate, string $endDate): array
    {
        $month = SqlCompat::monthExpression('date');
        $week = SqlCompat::isoWeekExpression('date');

        // ── Monthly Attendance Rate Trend ────────────────────────────────
        $monthlyTrend = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->selectRaw("
                    {$month} as month_key,
                    COUNT(*) as total_records,
                    COUNT(CASE WHEN status = 'present' THEN 1 END) as present_count,
                    COUNT(CASE WHEN status = 'late' THEN 1 END) as late_count,
                    COUNT(CASE WHEN status = 'absent' THEN 1 END) as absent_count,
                    COUNT(CASE WHEN status = 'half_day' THEN 1 END) as half_day_count,
                    COUNT(CASE WHEN status = 'sick_leave' THEN 1 END) as sick_leave_count,
                    COUNT(CASE WHEN status = 'annual_leave' THEN 1 END) as annual_leave_count,
                    COALESCE(AVG(worked_minutes), 0) as avg_worked_minutes
                ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get();

        $monthlyAttendanceRate = $monthlyTrend->map(function ($row) {
            $attended = $row->present_count + $row->late_count + $row->half_day_count;
            $rate = $row->total_records > 0 ? round(($attended / $row->total_records) * 100, 1) : 0;

            return [
                // Append '-01' to avoid Carbon day-overflow when today > days-in-target-month.
                'month' => Carbon::parse($row->month_key.'-01')->format('M Y'),
                'attendance_rate' => $rate,
                'present' => (int) $row->present_count,
                'late' => (int) $row->late_count,
                'absent' => (int) $row->absent_count,
                'half_day' => (int) $row->half_day_count,
                'sick_leave' => (int) $row->sick_leave_count,
                'annual_leave' => (int) $row->annual_leave_count,
                'avg_hours' => round((float) $row->avg_worked_minutes / 60, 1),
            ];
        })->values()->all();

        // ── Status Distribution (current period) ────────────────────────
        $statusDistribution = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->selectRaw('
                    status,
                    COUNT(*) as count
                ')
            ->groupBy('status')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => [
                'status' => $row->status,
                'count' => (int) $row->count,
            ])
            ->values()
            ->all();

        // ── Weekly Lateness Trend ────────────────────────────────────────
        $latenessTrend = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->where('status', 'late')
            ->selectRaw("
                    {$week} as week_key,
                    MIN(date) as week_start,
                    COUNT(*) as late_count
                ")
            ->groupBy('week_key')
            ->orderBy('week_key')
            ->get()
            ->map(fn ($row) => [
                'week' => Carbon::parse($row->week_start)->format('d M'),
                'late_count' => (int) $row->late_count,
            ])
            ->values()
            ->all();

        // ── Average Hours Worked per Day ────────────────────────────────
        $avgHoursTrend = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->whereNotNull('worked_minutes')
            ->where('worked_minutes', '>', 0)
            ->selectRaw("
                    {$month} as month_key,
                    ROUND(AVG(worked_minutes) / 60, 1) as avg_hours
                ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->map(fn ($row) => [
                'month' => Carbon::parse($row->month_key.'-01')->format('M Y'),
                'avg_hours' => (float) $row->avg_hours,
            ])
            ->values()
            ->all();

        return [
            'monthly_attendance_rate' => $monthlyAttendanceRate,
            'status_distribution' => $statusDistribution,
            'lateness_trend' => $latenessTrend,
            'avg_hours_trend' => $avgHoursTrend,
        ];
    }

    /**
     * @param  array<int, int>  $filteredEmployeeIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function getAttendanceComplianceMetrics(array $filteredEmployeeIds, string $startDate, string $endDate): array
    {
        $dateMonth = SqlCompat::monthExpression('date');
        $mismatchMonth = SqlCompat::monthExpression('mismatch_date');
        $correctionMonth = SqlCompat::monthExpression('created_at');

        // ── Work Mode Distribution (monthly stacked) ────────────────────
        $workModeTrend = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->whereNotNull('actual_work_mode')
            ->selectRaw("
                    {$dateMonth} as month_key,
                    actual_work_mode,
                    COUNT(*) as count
                ")
            ->groupBy('month_key', 'actual_work_mode')
            ->orderBy('month_key')
            ->get();

        // Pivot work mode data by month
        $workModeByMonth = [];
        foreach ($workModeTrend as $row) {
            $monthLabel = Carbon::parse($row->month_key.'-01')->format('M Y');
            if (! isset($workModeByMonth[$monthLabel])) {
                $workModeByMonth[$monthLabel] = ['month' => $monthLabel, 'office' => 0, 'remote' => 0, 'hybrid' => 0];
            }
            $mode = strtolower($row->actual_work_mode);
            if (isset($workModeByMonth[$monthLabel][$mode])) {
                $workModeByMonth[$monthLabel][$mode] = (int) $row->count;
            }
        }
        $workModeDistribution = array_values($workModeByMonth);

        // ── Top Late Employees ──────────────────────────────────────────
        $topLateEmployees = DB::table('attendances')
            ->join('staff_member_profiles', 'staff_member_profiles.id', '=', 'attendances.staff_member_id')
            ->join('users', 'users.id', '=', 'staff_member_profiles.user_id')
            ->whereIn('attendances.staff_member_id', $filteredEmployeeIds)
            ->whereBetween('attendances.date', [$startDate, $endDate])
            ->where('attendances.status', 'late')
            ->groupBy('attendances.staff_member_id', 'users.name', 'staff_member_profiles.code')
            ->selectRaw('
                    attendances.staff_member_id,
                    users.name as employee_name,
                    staff_member_profiles.code as employee_code,
                    COUNT(*) as late_count
                ')
            ->orderByDesc('late_count')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'staff_member_id' => (int) $row->staff_member_id,
                'employee_name' => $row->employee_name,
                'employee_code' => $row->employee_code,
                'late_count' => (int) $row->late_count,
            ])
            ->values()
            ->all();

        // ── Policy Mismatch Trend ───────────────────────────────────────
        $mismatchTrend = DB::table('attendance_policy_mismatches')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('mismatch_date', [$startDate, $endDate])
            ->selectRaw("
                    {$mismatchMonth} as month_key,
                    COUNT(*) as total,
                    COUNT(CASE WHEN status = 'resolved' THEN 1 END) as resolved
                ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->map(fn ($row) => [
                'month' => Carbon::parse($row->month_key.'-01')->format('M Y'),
                'total' => (int) $row->total,
                'resolved' => (int) $row->resolved,
            ])
            ->values()
            ->all();

        // ── Correction Request Rate ─────────────────────────────────────
        $correctionTrend = DB::table('attendance_corrections')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw("
                    {$correctionMonth} as month_key,
                    COUNT(*) as total,
                    COUNT(CASE WHEN status = 'approved' THEN 1 END) as approved,
                    COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rejected,
                    COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending
                ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->map(function ($row) {
                $approvalRate = $row->total > 0
                    ? round((($row->approved) / $row->total) * 100, 1)
                    : 0;

                return [
                    'month' => Carbon::parse($row->month_key.'-01')->format('M Y'),
                    'total' => (int) $row->total,
                    'approved' => (int) $row->approved,
                    'rejected' => (int) $row->rejected,
                    'pending' => (int) $row->pending,
                    'approval_rate' => $approvalRate,
                ];
            })
            ->values()
            ->all();

        return [
            'work_mode_distribution' => $workModeDistribution,
            'top_late_employees' => $topLateEmployees,
            'policy_mismatch_trend' => $mismatchTrend,
            'correction_trend' => $correctionTrend,
        ];
    }

    public function getLeaveAnalytics(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'leave_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $start = $parsed['start'];
            $end = $parsed['end'];
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);

            $month = SqlCompat::monthExpression('start_date');

            // ── Leave Requests by Month ──────────────────────────────────────
            $monthlyTrend = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
                ->selectRaw("
                    {$month} as month_key,
                    COUNT(*) as total,
                    COUNT(CASE WHEN status = 'approved' THEN 1 END) as approved,
                    COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rejected,
                    COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'total' => (int) $r->total,
                    'approved' => (int) $r->approved,
                    'rejected' => (int) $r->rejected,
                    'pending' => (int) $r->pending,
                ])
                ->values()->all();

            // ── Leave Type Distribution ──────────────────────────────────────
            $typeDistribution = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
                ->selectRaw('leave_type, COUNT(*) as count, COALESCE(SUM(total_days), 0) as total_days')
                ->groupBy('leave_type')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($r) => [
                    'type' => $r->leave_type,
                    'count' => (int) $r->count,
                    'total_days' => (int) $r->total_days,
                ])
                ->values()->all();

            // ── Approval Rate ───────────────────────────────────────────────
            $approvalStats = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
                ->selectRaw("
                    COUNT(*) as total,
                    COUNT(CASE WHEN status = 'approved' THEN 1 END) as approved,
                    COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rejected,
                    COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending
                ")
                ->first();

            $approvalRate = [
                'total' => (int) $approvalStats->total,
                'approved' => (int) $approvalStats->approved,
                'rejected' => (int) $approvalStats->rejected,
                'pending' => (int) $approvalStats->pending,
                'approval_percentage' => $approvalStats->total > 0
                    ? round(($approvalStats->approved / $approvalStats->total) * 100, 1)
                    : 0,
            ];

            // ── Average Leave Duration by Type ──────────────────────────────
            $avgDuration = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
                ->where('status', 'approved')
                ->selectRaw('leave_type, ROUND(AVG(total_days), 1) as avg_days')
                ->groupBy('leave_type')
                ->orderByDesc('avg_days')
                ->get()
                ->map(fn ($r) => ['type' => $r->leave_type, 'avg_days' => (float) $r->avg_days])
                ->values()->all();

            // ── Leave by Department ──────────────────────────────────────────
            $leaveByDepartment = DB::table('leave_requests')
                ->join('staff_member_profiles', 'staff_member_profiles.id', '=', 'leave_requests.staff_member_id')
                ->join('job_information', 'job_information.staff_member_id', '=', 'staff_member_profiles.id')
                ->join('teams', 'teams.id', '=', 'job_information.team_id')
                ->whereIn('leave_requests.staff_member_id', $filteredEmployeeIds)
                ->whereBetween('leave_requests.start_date', [$start->toDateString(), $end->toDateString()])
                ->where('leave_requests.status', 'approved')
                ->whereNotNull('teams.department')
                ->selectRaw('teams.department, leave_requests.leave_type, COALESCE(SUM(leave_requests.total_days), 0) as total_days')
                ->groupBy('teams.department', 'leave_requests.leave_type')
                ->orderBy('teams.department')
                ->get();

            // Pivot by department
            $deptLeaveMap = [];
            foreach ($leaveByDepartment as $row) {
                if (! isset($deptLeaveMap[$row->department])) {
                    $deptLeaveMap[$row->department] = ['department' => $row->department, 'total_days' => 0, 'types' => []];
                }
                $deptLeaveMap[$row->department]['total_days'] += (int) $row->total_days;
                $deptLeaveMap[$row->department]['types'][] = ['type' => $row->leave_type, 'days' => (int) $row->total_days];
            }
            $leaveByDept = array_values($deptLeaveMap);

            // ── Top Leave Takers ────────────────────────────────────────────
            $topLeaveTakers = DB::table('leave_requests')
                ->join('staff_member_profiles', 'staff_member_profiles.id', '=', 'leave_requests.staff_member_id')
                ->join('users', 'users.id', '=', 'staff_member_profiles.user_id')
                ->whereIn('leave_requests.staff_member_id', $filteredEmployeeIds)
                ->whereBetween('leave_requests.start_date', [$start->toDateString(), $end->toDateString()])
                ->where('leave_requests.status', 'approved')
                ->groupBy('leave_requests.staff_member_id', 'users.name', 'staff_member_profiles.code')
                ->selectRaw('leave_requests.staff_member_id, users.name, staff_member_profiles.code, SUM(leave_requests.total_days) as total_days, COUNT(*) as request_count')
                ->orderByDesc('total_days')
                ->limit(10)
                ->get()
                ->map(fn ($r) => [
                    'employee_name' => $r->name,
                    'employee_code' => $r->code,
                    'total_days' => (int) $r->total_days,
                    'request_count' => (int) $r->request_count,
                ])
                ->values()->all();

            // ── Sick Leave Proof Compliance ──────────────────────────────────
            $proofCompliance = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
                ->where('leave_type', 'sick_leave')
                ->where('status', 'approved')
                ->selectRaw("
                    COUNT(*) as total,
                    COUNT(CASE WHEN proof_file_path IS NOT NULL THEN 1 END) as with_proof,
                    COUNT(CASE WHEN proof_review_status = 'approved' THEN 1 END) as proof_approved
                ")
                ->first();

            $proofComplianceData = [
                'total_sick_leaves' => (int) $proofCompliance->total,
                'with_proof' => (int) $proofCompliance->with_proof,
                'proof_approved' => (int) $proofCompliance->proof_approved,
                'compliance_rate' => $proofCompliance->total > 0
                    ? round(($proofCompliance->with_proof / $proofCompliance->total) * 100, 1)
                    : 0,
            ];

            return [
                'period' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'label' => $parsed['label']],
                'monthly_trend' => $monthlyTrend,
                'type_distribution' => $typeDistribution,
                'approval_rate' => $approvalRate,
                'avg_duration_by_type' => $avgDuration,
                'leave_by_department' => $leaveByDept,
                'top_leave_takers' => $topLeaveTakers,
                'proof_compliance' => $proofComplianceData,
            ];
        });
    }

    public function getPayrollAnalytics(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'payroll_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $start = $parsed['start'];
            $end = $parsed['end'];
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);

            $month = SqlCompat::monthExpression('payrolls.salary_month');

            // ── Total Payroll Cost Trend ─────────────────────────────────────
            $costTrend = DB::table('payroll_details')
                ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
                ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereBetween('payrolls.salary_month', [$start->toDateString(), $end->toDateString()])
                ->selectRaw("
                    {$month} as month_key,
                    COALESCE(SUM(payroll_details.final_salary), 0) as total_salary,
                    COALESCE(SUM(payroll_details.deduction_amount), 0) as total_deductions,
                    COUNT(DISTINCT payroll_details.staff_member_id) as employee_count,
                    ROUND(AVG(payroll_details.final_salary), 2) as avg_salary
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'total_salary' => round((float) $r->total_salary, 2),
                    'total_deductions' => round((float) $r->total_deductions, 2),
                    'employee_count' => (int) $r->employee_count,
                    'avg_salary' => round((float) $r->avg_salary, 2),
                ])
                ->values()->all();

            // ── Salary Distribution Histogram ────────────────────────────────
            $salaryDistribution = DB::table('payroll_details')
                ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
                ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereRaw("payrolls.salary_month = (SELECT MAX(p2.salary_month) FROM payrolls p2 WHERE p2.status IN ('".PayrollStatus::APPROVED->value."', '".PayrollStatus::PAID->value."'))")
                ->selectRaw("
                    CASE
                        WHEN final_salary < 3000000 THEN '<3M'
                        WHEN final_salary BETWEEN 3000000 AND 5000000 THEN '3-5M'
                        WHEN final_salary BETWEEN 5000001 AND 8000000 THEN '5-8M'
                        WHEN final_salary BETWEEN 8000001 AND 12000000 THEN '8-12M'
                        WHEN final_salary BETWEEN 12000001 AND 20000000 THEN '12-20M'
                        ELSE '20M+'
                    END as salary_range,
                    COUNT(*) as count
                ")
                ->groupBy('salary_range')
                ->orderByRaw("CASE salary_range WHEN '<3M' THEN 1 WHEN '3-5M' THEN 2 WHEN '5-8M' THEN 3 WHEN '8-12M' THEN 4 WHEN '12-20M' THEN 5 WHEN '20M+' THEN 6 ELSE 7 END")
                ->get()
                ->map(fn ($r) => ['range' => $r->salary_range, 'count' => (int) $r->count])
                ->values()->all();

            // ── Tax & BPJS Contribution Trend ────────────────────────────────
            $taxBpjsTrend = DB::table('payroll_details')
                ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
                ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereBetween('payrolls.salary_month', [$start->toDateString(), $end->toDateString()])
                ->selectRaw("
                    {$month} as month_key,
                    COALESCE(SUM(payroll_details.pph21_amount), 0) as pph21,
                    COALESCE(SUM(payroll_details.bpjs_tk_employee + payroll_details.bpjs_tk_employer), 0) as bpjs_tk,
                    COALESCE(SUM(payroll_details.bpjs_kes_employee + payroll_details.bpjs_kes_employer), 0) as bpjs_kes
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'pph21' => round((float) $r->pph21, 2),
                    'bpjs_tk' => round((float) $r->bpjs_tk, 2),
                    'bpjs_kes' => round((float) $r->bpjs_kes, 2),
                ])
                ->values()->all();

            // ── Cost per Department ──────────────────────────────────────────
            $costByDepartment = DB::table('payroll_details')
                ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
                ->join('job_information', 'job_information.staff_member_id', '=', 'payroll_details.staff_member_id')
                ->join('teams', 'teams.id', '=', 'job_information.team_id')
                ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereRaw("payrolls.salary_month = (SELECT MAX(p2.salary_month) FROM payrolls p2 WHERE p2.status IN ('".PayrollStatus::APPROVED->value."', '".PayrollStatus::PAID->value."'))")
                ->whereNotNull('teams.department')
                ->selectRaw('
                    teams.department,
                    COALESCE(SUM(payroll_details.final_salary), 0) as total_cost,
                    ROUND(AVG(payroll_details.final_salary), 2) as avg_salary,
                    COUNT(DISTINCT payroll_details.staff_member_id) as employee_count
                ')
                ->groupBy('teams.department')
                ->orderByDesc('total_cost')
                ->get()
                ->map(fn ($r) => [
                    'department' => $r->department,
                    'total_cost' => round((float) $r->total_cost, 2),
                    'avg_salary' => round((float) $r->avg_salary, 2),
                    'employee_count' => (int) $r->employee_count,
                ])
                ->values()->all();

            // ── Deduction Breakdown (latest month) ──────────────────────────
            $deductionBreakdown = DB::table('payroll_details')
                ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
                ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereRaw("payrolls.salary_month = (SELECT MAX(p2.salary_month) FROM payrolls p2 WHERE p2.status IN ('".PayrollStatus::APPROVED->value."', '".PayrollStatus::PAID->value."'))")
                ->selectRaw('
                    COALESCE(SUM(payroll_details.deduction_amount), 0) as attendance_deductions,
                    COALESCE(SUM(payroll_details.pph21_amount), 0) as tax,
                    COALESCE(SUM(payroll_details.bpjs_tk_employee), 0) as bpjs_tk_employee,
                    COALESCE(SUM(payroll_details.bpjs_kes_employee), 0) as bpjs_kes_employee
                ')
                ->first();

            $deductionData = [
                ['category' => 'Attendance Deductions', 'amount' => round((float) $deductionBreakdown->attendance_deductions, 2)],
                ['category' => 'PPh21 Tax', 'amount' => round((float) $deductionBreakdown->tax, 2)],
                ['category' => 'BPJS TK (Employee)', 'amount' => round((float) $deductionBreakdown->bpjs_tk_employee, 2)],
                ['category' => 'BPJS Kes (Employee)', 'amount' => round((float) $deductionBreakdown->bpjs_kes_employee, 2)],
            ];

            return [
                'period' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'label' => $parsed['label']],
                'cost_trend' => $costTrend,
                'salary_distribution' => $salaryDistribution,
                'tax_bpjs_trend' => $taxBpjsTrend,
                'cost_by_department' => $costByDepartment,
                'deduction_breakdown' => $deductionData,
            ];
        });
    }

    public function getProjectAnalytics(string $period, ?int $projectId): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'projects_'.md5(json_encode([$period, $projectId])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $projectId) {
            $start = $parsed['start'];
            $end = $parsed['end'];

            $month = SqlCompat::monthExpression('project_task_status_logs.changed_at');

            // ── Task Velocity (tasks completed per month) ───────────────────
            $taskVelocity = DB::table('project_task_status_logs')
                ->join('project_tasks', 'project_tasks.id', '=', 'project_task_status_logs.project_task_id')
                ->where('project_task_status_logs.to_status', 'done')
                ->whereBetween('project_task_status_logs.changed_at', [$start->toDateString(), $end->toDateString()])
                ->when($projectId, fn ($q) => $q->where('project_tasks.project_id', $projectId))
                ->selectRaw("
                    {$month} as month_key,
                    COUNT(*) as completed_count
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'completed' => (int) $r->completed_count,
                ])
                ->values()->all();

            // ── Task Status Distribution ─────────────────────────────────────
            $taskStatusDistribution = DB::table('project_tasks')
                ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
                ->selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($r) => ['status' => $r->status, 'count' => (int) $r->count])
                ->values()->all();

            // ── Task Priority Distribution ───────────────────────────────────
            $taskPriorityDistribution = DB::table('project_tasks')
                ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
                ->selectRaw('priority, COUNT(*) as count')
                ->groupBy('priority')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($r) => ['priority' => $r->priority, 'count' => (int) $r->count])
                ->values()->all();

            // ── Overdue Tasks ────────────────────────────────────────────────
            $overdueTasks = DB::table('project_tasks')
                ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
                ->whereNotNull('due_date')
                ->where('due_date', '<', now()->toDateString())
                ->whereNotIn('status', ['done', 'cancelled'])
                ->count();

            $totalActiveTasks = DB::table('project_tasks')
                ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
                ->whereNotIn('status', ['done', 'cancelled'])
                ->count();

            // ── Project Status Overview ──────────────────────────────────────
            $projectStatusOverview = DB::table('projects')
                ->selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($r) => ['status' => $r->status, 'count' => (int) $r->count])
                ->values()->all();

            // ── Project Type Distribution ────────────────────────────────────
            $projectTypeDistribution = DB::table('projects')
                ->whereNotNull('type')
                ->selectRaw('type, COUNT(*) as count')
                ->groupBy('type')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($r) => ['type' => $r->type, 'count' => (int) $r->count])
                ->values()->all();

            // ── Team Productivity (tasks completed per team per month) ──────
            $teamProductivity = DB::table('project_task_status_logs')
                ->join('project_tasks', 'project_tasks.id', '=', 'project_task_status_logs.project_task_id')
                ->join('team_members', function ($join) {
                    $join->on('team_members.staff_member_id', '=', 'project_tasks.assignee_id')
                        ->whereNull('team_members.left_at');
                })
                ->join('teams', 'teams.id', '=', 'team_members.team_id')
                ->where('project_task_status_logs.to_status', 'done')
                ->whereBetween('project_task_status_logs.changed_at', [$start->toDateString(), $end->toDateString()])
                ->when($projectId, fn ($q) => $q->where('project_tasks.project_id', $projectId))
                ->selectRaw('teams.name as team_name, COUNT(*) as completed_count')
                ->groupBy('teams.id', 'teams.name')
                ->orderByDesc('completed_count')
                ->get()
                ->map(fn ($r) => [
                    'team_name' => $r->team_name,
                    'completed' => (int) $r->completed_count,
                ])
                ->values()->all();

            return [
                'period' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'label' => $parsed['label']],
                'task_velocity' => $taskVelocity,
                'task_status_distribution' => $taskStatusDistribution,
                'task_priority_distribution' => $taskPriorityDistribution,
                'overdue_tasks' => $overdueTasks,
                'total_active_tasks' => $totalActiveTasks,
                'project_status_overview' => $projectStatusOverview,
                'project_type_distribution' => $projectTypeDistribution,
                'team_productivity' => $teamProductivity,
            ];
        });
    }

    /**
     * Get filtered employee IDs based on department and team filters.
     */
    /**
     * @return array<int, int>
     */
    private function getFilteredEmployeeIds(?string $department, ?int $teamId): array
    {
        return DB::table('staff_member_profiles')
            ->select('staff_member_profiles.id')
            ->whereNull('staff_member_profiles.deleted_at')
            ->when($department, function ($q) use ($department) {
                $q->join('job_information as ji_filter', 'ji_filter.staff_member_id', '=', 'staff_member_profiles.id')
                    ->join('teams as t_filter', 't_filter.id', '=', 'ji_filter.team_id')
                    ->where('t_filter.department', $department);
            })
            ->when($teamId, function ($q) use ($teamId) {
                $q->join('team_members as tm_filter', 'tm_filter.staff_member_id', '=', 'staff_member_profiles.id')
                    ->where('tm_filter.team_id', $teamId)
                    ->whereNull('tm_filter.left_at');
            })
            ->pluck('id')
            ->toArray();
    }

    /**
     * Parse a period string into start/end Carbon dates, a human-readable label, and month count.
     *
     * @return array{start: Carbon, end: Carbon, label: string, months: int}
     */
    private function parsePeriod(string $period, ?string $timezone = null): array
    {
        $end = Carbon::today($timezone);

        return match (true) {
            $period === 'ytd' => [
                'start' => $end->copy()->startOfYear(),
                'end' => $end,
                'label' => 'Year to Date ('.$end->year.')',
                'months' => $end->month,
            ],
            str_ends_with($period, 'm') => (function () use ($period, $end) {
                $months = (int) rtrim($period, 'm');
                $months = max(1, $months);
                $start = $end->copy()->subMonths($months)->startOfMonth();

                return [
                    'start' => $start,
                    'end' => $end,
                    'label' => "Last {$months} Months",
                    'months' => $months,
                ];
            })(),
            default => [
                'start' => $end->copy()->subMonths(6)->startOfMonth(),
                'end' => $end,
                'label' => 'Last 6 Months',
                'months' => 6,
            ],
        };
    }

    /**
     * Get turnover rate metrics from snapshots
     */
    public function getTurnoverRate(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'workforce',
            'turnover_rate',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'average' => 0];
    }

    /**
     * Get average tenure metrics
     */
    public function getAverageTenure(?string $department): array
    {
        $latest = DB::table('analytics_snapshots')
            ->where('metric_type', 'workforce')
            ->where('metric_name', 'average_tenure_days')
            ->orderByDesc('period_end')
            ->first();

        return [
            'average_tenure_days' => $latest ? (float) $latest->value : 0,
            'average_tenure_years' => $latest ? round($latest->value / 365, 1) : 0,
        ];
    }

    /**
     * Get new hire trends
     */
    public function getNewHireTrends(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'workforce',
            'new_hires',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'total' => 0];
    }

    /**
     * Get attendance compliance rate
     */
    public function getAttendanceComplianceRate(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'attendance',
            'compliance_rate',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'average' => 0];
    }

    /**
     * Get attendance patterns (day of week analysis)
     */
    public function getAttendancePatterns(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $start = $parsed['start'];
        $end = $parsed['end'];

        $dayOfWeek = SqlCompat::dayOfWeekExpression('date');
        $dayNames = [
            1 => 'Sunday',
            2 => 'Monday',
            3 => 'Tuesday',
            4 => 'Wednesday',
            5 => 'Thursday',
            6 => 'Friday',
            7 => 'Saturday',
        ];

        $patterns = DB::table('attendances')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw("
                {$dayOfWeek} as day_number,
                COUNT(*) as total_records,
                COUNT(CASE WHEN status IN ('present', 'late', 'half_day') THEN 1 END) as attended,
                COUNT(CASE WHEN status = 'late' THEN 1 END) as late_count
            ")
            ->groupBy('day_number')
            ->orderBy('day_number')
            ->get()
            ->map(fn ($r) => [
                'day' => $dayNames[(int) $r->day_number] ?? '',
                'attendance_rate' => $r->total_records > 0 ? round(($r->attended / $r->total_records) * 100, 2) : 0,
                'late_rate' => $r->attended > 0 ? round(($r->late_count / $r->attended) * 100, 2) : 0,
            ])
            ->values()->all();

        return ['patterns' => $patterns];
    }

    /**
     * Get remote vs office ratio
     */
    public function getRemoteOfficeRatio(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'attendance',
            'remote_ratio',
            'daily',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'average_remote_ratio' => 0];
    }

    /**
     * Get leave utilization rate
     */
    public function getLeaveUtilizationRate(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'leave',
            'utilization_rate',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'average' => 0];
    }

    /**
     * Get leave balance trends
     */
    public function getLeaveBalanceTrends(string $period, ?string $department): array
    {
        ['start' => $start, 'end' => $end] = $this->parsePeriod($period);
        $usageStart = $start->copy()->startOfYear();
        $startDate = $usageStart->toDateString();
        $endExclusive = $end->copy()->addDay()->toDateString();

        $entitlements = LeaveEntitlement::query()
            ->where('is_eligible', true)
            ->where('quota_scope', 'annual')
            ->whereNotNull('quota_days')
            ->get(['employment_type', 'leave_type', 'quota_days'])
            ->groupBy('employment_type')
            ->map(fn ($policies) => $policies->pluck('quota_days', 'leave_type'));
        if ($entitlements->isEmpty()) {
            return ['trends' => []];
        }
        $leaveTypes = $entitlements->flatMap(fn ($policies) => $policies->keys())->unique()->values();

        $employees = StaffMemberProfile::query()
            ->withWhereHas('jobInformation', fn ($query) => $query
                ->select('id', 'staff_member_id', 'employment_type', 'start_date')
                ->where('start_date', '<', $endExclusive)
                ->where('status', '!=', JobStatus::RESIGNED)
                ->when($department, fn ($jobs) => $jobs
                    ->whereHas('team', fn ($teams) => $teams->where('department', $department))))
            ->with([
                'leaveRequests' => fn ($query) => $query
                    ->select('id', 'staff_member_id', 'leave_type', 'start_date', 'end_date')
                    ->where('status', 'approved')
                    ->whereIn('leave_type', $leaveTypes)
                    ->where('start_date', '<', $endExclusive)
                    ->where('end_date', '>=', $startDate),
            ])
            ->select('id')
            ->lazyById();

        $holidays = HolidayCalendar::query()
            ->where('date', '>=', $startDate)
            ->where('date', '<', $endExclusive)
            ->get(['date', 'applies_to'])
            ->groupBy(fn (HolidayCalendar $holiday) => $holiday->date->toDateString());
        $workingWeekdays = [];
        $totals = [];

        foreach ($employees as $employee) {
            $type = AttendanceHelper::normalizeEmploymentType($employee->jobInformation->employment_type);
            $quotas = $entitlements->get($type, []);
            $firstEligibleDate = $employee->jobInformation->start_date->max($usageStart);
            $usedByTypeAndYear = [];

            foreach ($employee->leaveRequests as $leave) {
                $leaveType = AttendanceHelper::leaveTypeValue($leave);
                if (! isset($quotas[$leaveType])) {
                    continue;
                }

                $workingWeekdays[$type] ??= AttendanceHelper::resolveScheduledWeekdays($type);
                $first = $leave->start_date->max($firstEligibleDate)->copy();
                $last = $leave->end_date->min($end);
                for ($date = $first; $date->lte($last); $date->addDay()) {
                    if (! $workingWeekdays[$type]->contains(strtolower($date->englishDayOfWeek))) {
                        continue;
                    }

                    $isHoliday = $holidays->get($date->toDateString())?->contains(
                        fn (HolidayCalendar $holiday) => $holiday->applies_to === null || in_array($type, $holiday->applies_to, true)
                    );
                    if (! $isHoliday) {
                        $usedByTypeAndYear[$leaveType][$date->year] = ($usedByTypeAndYear[$leaveType][$date->year] ?? 0) + 1;
                    }
                }
            }

            foreach ($quotas as $leaveType => $quota) {
                $totals[$leaveType] ??= ['entitled' => 0, 'used' => 0, 'remaining' => 0];
                for ($year = $firstEligibleDate->year; $year <= $end->year; $year++) {
                    $used = $usedByTypeAndYear[$leaveType][$year] ?? 0;
                    $totals[$leaveType]['entitled'] += (float) $quota;
                    $totals[$leaveType]['used'] += $used;
                    $totals[$leaveType]['remaining'] += max(0, (float) $quota - $used);
                }
            }
        }

        ksort($totals);
        $trends = [];
        foreach ($totals as $leaveType => ['entitled' => $entitled, 'used' => $used, 'remaining' => $remaining]) {
            $trends[] = [
                'leave_type' => $leaveType,
                'entitled' => $entitled,
                'used' => $used,
                'remaining' => $remaining,
                'utilization_rate' => $entitled > 0 ? round($used / $entitled * 100, 2) : 0,
            ];
        }

        return ['trends' => $trends];
    }

    /**
     * Get peak leave periods
     */
    public function getPeakLeavePeriods(string $period): array
    {
        $parsed = $this->parsePeriod($period);
        $start = $parsed['start'];
        $end = $parsed['end'];

        $month = SqlCompat::monthExpression('start_date');
        $dayDiff = SqlCompat::dateDiffDaysExpression('start_date', 'end_date');

        $peaks = DB::table('leave_requests')
            ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
            ->where('status', 'approved')
            ->selectRaw("
                {$month} as month,
                COUNT(*) as request_count,
                SUM({$dayDiff} + 1) as total_days
            ")
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($r) => [
                'month' => $r->month,
                'requests' => (int) $r->request_count,
                'total_days' => (int) $r->total_days,
            ])
            ->values()->all();

        return ['peak_periods' => $peaks];
    }

    /**
     * Get payroll cost trends
     */
    public function getPayrollCostTrends(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        $costData = $this->getSnapshotMetric(
            'payroll',
            'total_cost',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        );

        $perEmployeeData = $this->getSnapshotMetric(
            'payroll',
            'cost_per_employee',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        );

        return [
            'total_cost_trend' => $costData['data'] ?? [],
            'cost_per_employee_trend' => $perEmployeeData['data'] ?? [],
        ];
    }

    /**
     * Get salary distribution
     */
    public function getSalaryDistribution(?string $department): array
    {
        $query = DB::table('payroll_details')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
            ->join('staff_member_profiles', 'staff_member_profiles.id', '=', 'payroll_details.staff_member_id')
            ->where('payrolls.status', 'paid')
            ->whereNull('staff_member_profiles.deleted_at');

        if ($department) {
            $query->join('job_information', 'job_information.staff_member_id', '=', 'staff_member_profiles.id')
                ->join('teams', 'teams.id', '=', 'job_information.team_id')
                ->where('teams.department', $department);
        }

        $distribution = $query
            ->selectRaw("
                CASE
                    WHEN original_salary < 5000000 THEN '< 5M'
                    WHEN original_salary < 10000000 THEN '5M - 10M'
                    WHEN original_salary < 15000000 THEN '10M - 15M'
                    WHEN original_salary < 20000000 THEN '15M - 20M'
                    ELSE '> 20M'
                END as salary_range,
                COUNT(DISTINCT payroll_details.staff_member_id) as employee_count
            ")
            ->groupBy('salary_range')
            ->get()
            ->map(fn ($r) => [
                'range' => $r->salary_range,
                'count' => (int) $r->employee_count,
            ])
            ->values()->all();

        return ['distribution' => $distribution];
    }

    /**
     * Get deduction analysis
     */
    public function getDeductionAnalysis(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'payroll',
            'deduction_rate',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'average' => 0];
    }

    /**
     * Get project timeline adherence
     */
    public function getProjectTimelineAdherence(string $period): array
    {
        $timezone = Company::current()?->timezone ?? 'Asia/Jakarta';
        $parsed = $this->parsePeriod($period, $timezone);
        $start = $parsed['start'];
        $end = $parsed['end'];

        $projects = DB::table('projects')
            ->whereBetween('end_date', [$start->toDateString(), $end->toDateString()])
            ->where('status', ProjectStatus::COMPLETED->value)
            ->whereNull('deleted_at')
            // Legacy completions without a recorded date cannot be classified.
            ->whereNotNull('completed_at')
            ->select('id', 'completed_at', 'end_date')
            ->lazyById();

        $totalCompleted = 0;
        $onTime = 0;
        foreach ($projects as $project) {
            $totalCompleted++;
            if (Carbon::parse($project->completed_at, 'UTC')->setTimezone($timezone)->toDateString() <= $project->end_date) {
                $onTime++;
            }
        }

        return [
            'adherence_rate' => $totalCompleted > 0 ? round($onTime / $totalCompleted * 100, 2) : 0,
            'total_completed' => $totalCompleted,
            'on_time' => $onTime,
            'late' => $totalCompleted - $onTime,
        ];
    }

    /**
     * Get task velocity
     */
    public function getTaskVelocity(string $period, ?int $teamId): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'project',
            'task_velocity',
            'monthly',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'average' => 0];
    }

    /**
     * Get overdue trends
     */
    public function getOverdueTrends(string $period): array
    {
        $parsed = $this->parsePeriod($period);

        return $this->getSnapshotMetric(
            'project',
            'overdue_tasks',
            'daily',
            $parsed['start']->toDateString(),
            $parsed['end']->toDateString()
        ) ?? ['data' => [], 'current' => 0];
    }

    /**
     * Helper method to retrieve snapshot metrics
     */
    public function getSnapshotMetric(
        string $metricType,
        string $metricName,
        string $periodType,
        string $startDate,
        string $endDate
    ): ?array {
        $snapshots = DB::table('analytics_snapshots')
            ->where('metric_type', $metricType)
            ->where('metric_name', $metricName)
            ->where('period_type', $periodType)
            ->whereBetween('period_start', [$startDate, $endDate])
            ->orderBy('period_start')
            ->get();

        if ($snapshots->isEmpty()) {
            return null;
        }

        $data = $snapshots->map(fn ($s) => [
            'period' => $s->period_start,
            'value' => (float) $s->value,
            'metadata' => json_decode($s->metadata, true),
        ])->values()->all();

        $average = $snapshots->avg('value');

        return [
            'data' => $data,
            'average' => round($average, 2),
            'latest' => (float) $snapshots->last()->value,
        ];
    }

    public function managerCanReadPerformanceScope(int $userId, int $teamId, ?int $staffMemberId): bool
    {
        $team = Team::query()->where('team_lead_id', $userId)->find($teamId);
        if (! $team) {
            return false;
        }

        return $staffMemberId === null || $team->members()
            ->where('staff_member_id', $staffMemberId)->whereHas('staffMember')->exists();
    }

    /**
     * Get team performance summary
     */
    public function getTeamPerformanceSummary(int $teamId, ?int $cycleId = null): array
    {
        $query = DB::table('performance_reviews as pr')
            ->join('staff_member_profiles as ep', 'pr.staff_member_id', '=', 'ep.id')
            ->join('team_members as tm', 'tm.staff_member_id', '=', 'ep.id')
            ->join('users as u', 'ep.user_id', '=', 'u.id')
            ->where('tm.team_id', $teamId)
            ->whereNull('tm.left_at')
            ->whereNull('ep.deleted_at');

        if ($cycleId) {
            $query->where('pr.cycle_id', $cycleId);
        }

        $reviews = $query->select(
            'pr.id',
            'pr.staff_member_id',
            'pr.final_rating as overall_rating',
            'pr.status',
            'u.name as employee_name'
        )->get();

        $totalReviews = $reviews->count();
        $completedReviews = $reviews->where('status', 'completed')->count();
        $averageRating = $reviews->where('overall_rating', '>', 0)->avg('overall_rating');

        return [
            'team_id' => $teamId,
            'total_reviews' => $totalReviews,
            'completed_reviews' => $completedReviews,
            'completion_rate' => $totalReviews > 0 ? round(($completedReviews / $totalReviews) * 100, 1) : 0,
            'average_rating' => $averageRating ? round($averageRating, 2) : null,
            'reviews' => $reviews->toArray(),
        ];
    }

    /**
     * Get company-wide performance summary
     */
    public function getCompanyPerformanceSummary(?int $cycleId = null): array
    {
        $query = DB::table('performance_reviews as pr')
            ->join('staff_member_profiles as ep', 'pr.staff_member_id', '=', 'ep.id')
            ->whereNull('ep.deleted_at');

        if ($cycleId) {
            $query->where('pr.cycle_id', $cycleId);
        }

        $reviews = $query->select(
            'pr.id',
            'pr.staff_member_id',
            'pr.final_rating as overall_rating',
            'pr.status'
        )->get();

        $totalReviews = $reviews->count();
        $completedReviews = $reviews->where('status', 'completed')->count();
        $averageRating = $reviews->where('overall_rating', '>', 0)->avg('overall_rating');

        // Rating distribution
        $ratingDistribution = $reviews
            ->where('overall_rating', '>', 0)
            ->groupBy('overall_rating')
            ->map(fn ($group) => $group->count())
            ->toArray();

        // Status breakdown
        $statusBreakdown = $reviews
            ->groupBy('status')
            ->map(fn ($group) => $group->count())
            ->toArray();

        return [
            'total_reviews' => $totalReviews,
            'completed_reviews' => $completedReviews,
            'completion_rate' => $totalReviews > 0 ? round(($completedReviews / $totalReviews) * 100, 1) : 0,
            'average_rating' => $averageRating ? round($averageRating, 2) : null,
            'rating_distribution' => $ratingDistribution,
            'status_breakdown' => $statusBreakdown,
        ];
    }

    /**
     * Get rating distribution across the company
     */
    public function getRatingDistribution(?int $cycleId = null): array
    {
        $query = DB::table('performance_reviews as pr')
            ->join('staff_member_profiles as ep', 'pr.staff_member_id', '=', 'ep.id')
            ->whereNull('ep.deleted_at')
            ->where('pr.status', 'completed')
            ->whereNotNull('pr.final_rating');

        if ($cycleId) {
            $query->where('pr.cycle_id', $cycleId);
        }

        $ratings = $query->select('pr.final_rating as overall_rating')->get();

        $distribution = [
            1 => 0,
            2 => 0,
            3 => 0,
            4 => 0,
            5 => 0,
        ];

        foreach ($ratings as $rating) {
            $ratingValue = (int) $rating->overall_rating;
            if (isset($distribution[$ratingValue])) {
                $distribution[$ratingValue]++;
            }
        }

        $total = $ratings->count();

        return [
            'distribution' => $distribution,
            'percentages' => array_map(
                fn ($count) => $total > 0 ? round(($count / $total) * 100, 1) : 0,
                $distribution
            ),
            'total' => $total,
            'average' => $total > 0 ? round($ratings->avg('overall_rating'), 2) : null,
        ];
    }

    /**
     * Get goal completion rate metrics
     */
    public function getGoalCompletionRate(?int $employeeId = null, ?int $teamId = null): array
    {
        $query = DB::table('performance_goals as pg')
            ->join('staff_member_profiles as ep', 'pg.staff_member_id', '=', 'ep.id')
            ->whereNull('ep.deleted_at');

        if ($employeeId) {
            $query->where('pg.staff_member_id', $employeeId);
        }

        if ($teamId) {
            $query->join('team_members as tm', 'tm.staff_member_id', '=', 'ep.id')
                ->where('tm.team_id', $teamId)
                ->whereNull('tm.left_at');
        }

        $goals = $query->select(
            'pg.id',
            'pg.staff_member_id',
            'pg.title',
            'pg.status',
            'pg.completion_percentage as progress_percentage',
            'pg.category',
            'pg.due_date as target_date'
        )->get();

        $totalGoals = $goals->count();
        $completedGoals = $goals->where('status', 'completed')->count();
        $inProgressGoals = $goals->where('status', 'in_progress')->count();
        $notStartedGoals = $goals->where('status', 'not_started')->count();

        // Average progress
        $averageProgress = $goals->avg('progress_percentage');

        // Goals by category
        $byCategory = $goals->groupBy('category')->map(function ($categoryGoals) {
            $total = $categoryGoals->count();
            $completed = $categoryGoals->where('status', 'completed')->count();

            return [
                'total' => $total,
                'completed' => $completed,
                'completion_rate' => $total > 0 ? round(($completed / $total) * 100, 1) : 0,
            ];
        })->toArray();

        // Overdue goals
        $now = Carbon::now()->toDateString();
        $overdueGoals = $goals->filter(function ($goal) use ($now) {
            return $goal->status !== 'completed'
                && $goal->status !== 'cancelled'
                && $goal->target_date < $now;
        })->count();

        return [
            'total_goals' => $totalGoals,
            'completed_goals' => $completedGoals,
            'in_progress_goals' => $inProgressGoals,
            'not_started_goals' => $notStartedGoals,
            'completion_rate' => $totalGoals > 0 ? round(($completedGoals / $totalGoals) * 100, 1) : 0,
            'average_progress' => $averageProgress ? round($averageProgress, 1) : 0,
            'by_category' => $byCategory,
            'overdue_goals' => $overdueGoals,
        ];
    }

    /**
     * Get feedback metrics
     */
    public function getFeedbackMetrics(?int $employeeId = null, ?int $teamId = null): array
    {
        $query = DB::table('performance_feedback as pf')
            ->join('staff_member_profiles as ep', 'pf.staff_member_id', '=', 'ep.id')
            ->whereNull('ep.deleted_at');

        if ($employeeId) {
            $query->where(function ($q) use ($employeeId) {
                $q->where('pf.staff_member_id', $employeeId)
                    ->orWhere('pf.given_by', $employeeId);
            });
        }

        if ($teamId) {
            $query->join('team_members as tm', 'tm.staff_member_id', '=', 'ep.id')
                ->where('tm.team_id', $teamId)
                ->whereNull('tm.left_at');
        }

        $feedback = $query->select(
            'pf.id',
            'pf.staff_member_id',
            'pf.given_by as giver_id',
            'pf.feedback_type',
            'pf.is_private',
            'pf.created_at'
        )->get();

        $employeeCount = $employeeId ? 0 : DB::table('staff_member_profiles')->whereNull('deleted_at')
            ->when($teamId, function ($query) use ($teamId) {
                $query->whereIn('id', function ($members) use ($teamId) {
                    $members->select('staff_member_id')->from('team_members')
                        ->where('team_id', $teamId)->whereNull('left_at');
                });
            })->count();

        $totalFeedback = $feedback->count();

        // Feedback by type
        $byType = $feedback->groupBy('feedback_type')->map(fn ($group) => $group->count())->toArray();

        // Recent feedback (last 30 days)
        $thirtyDaysAgo = Carbon::now()->subDays(30);
        $recentFeedback = $feedback->filter(fn ($f) => Carbon::parse($f->created_at)->gte($thirtyDaysAgo))->count();

        return [
            'total_feedback' => $totalFeedback,
            'by_type' => $byType,
            'recent_feedback_30d' => $recentFeedback,
            'average_per_employee' => $employeeId ? null : ($employeeCount > 0 ? round($totalFeedback / $employeeCount, 2) : 0),
        ];
    }

    private function getEmployeeKpis(array $filteredEmployeeIds, Carbon $start, Carbon $prevStart): array
    {
        $currentCount = DB::table('staff_member_profiles')
            ->whereIn('staff_member_profiles.id', $filteredEmployeeIds)
            ->join('job_information', 'job_information.staff_member_id', '=', 'staff_member_profiles.id')
            ->where('job_information.start_date', '<=', $start->endOfMonth()->toDateString())
            ->count();

        $previousCount = DB::table('staff_member_profiles')
            ->whereIn('staff_member_profiles.id', $filteredEmployeeIds)
            ->join('job_information', 'job_information.staff_member_id', '=', 'staff_member_profiles.id')
            ->where('job_information.start_date', '<=', $prevStart->endOfMonth()->toDateString())
            ->count();

        $employeeChange = $previousCount > 0
            ? round((($currentCount - $previousCount) / $previousCount) * 100, 1)
            : 0;

        $newHires = DB::table('staff_member_profiles')
            ->whereIn('staff_member_profiles.id', $filteredEmployeeIds)
            ->join('job_information', 'job_information.staff_member_id', '=', 'staff_member_profiles.id')
            ->whereBetween('job_information.start_date', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->count();

        return [
            'total_employees' => $currentCount,
            'employee_change' => $employeeChange,
            'new_hires' => $newHires,
        ];
    }

    private function getAttendanceKpis(array $filteredEmployeeIds, Carbon $start, Carbon $end, Carbon $prevStart, Carbon $prevEnd): array
    {
        $attendanceStats = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw("
                COUNT(*) as total,
                COUNT(CASE WHEN status IN ('present', 'late', 'half_day') THEN 1 END) as attended
            ")
            ->first();

        $currentRate = $attendanceStats->total > 0
            ? round(($attendanceStats->attended / $attendanceStats->total) * 100, 1)
            : 0;

        $prevAttendanceStats = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$prevStart->toDateString(), $prevEnd->toDateString()])
            ->selectRaw("
                COUNT(*) as total,
                COUNT(CASE WHEN status IN ('present', 'late', 'half_day') THEN 1 END) as attended
            ")
            ->first();

        $prevRate = $prevAttendanceStats->total > 0
            ? round(($prevAttendanceStats->attended / $prevAttendanceStats->total) * 100, 1)
            : 0;

        return [
            'attendance_rate' => $currentRate,
            'attendance_change' => round($currentRate - $prevRate, 1),
        ];
    }

    private function getSalaryKpis(array $filteredEmployeeIds, Carbon $start, Carbon $end, Carbon $prevStart, Carbon $prevEnd): array
    {
        $salaryStats = DB::table('payroll_details')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
            ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
            ->whereBetween('payrolls.salary_month', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('
                COALESCE(SUM(payroll_details.final_salary), 0) as total_salary,
                COUNT(DISTINCT payroll_details.staff_member_id) as employees_paid
            ')
            ->first();

        $currentTotalSalary = (float) $salaryStats->total_salary;
        $employeesPaid = (int) $salaryStats->employees_paid;
        $avgSalary = $employeesPaid > 0 ? round($currentTotalSalary / $employeesPaid, 2) : 0;

        $prevSalaryStats = DB::table('payroll_details')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
            ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
            ->whereBetween('payrolls.salary_month', [$prevStart->toDateString(), $prevEnd->toDateString()])
            ->selectRaw('COALESCE(SUM(payroll_details.final_salary), 0) as total_salary')
            ->first();

        $prevTotalSalary = (float) $prevSalaryStats->total_salary;
        $payrollChange = $prevTotalSalary > 0
            ? round((($currentTotalSalary - $prevTotalSalary) / $prevTotalSalary) * 100, 1)
            : 0;

        return [
            'total_payroll_cost' => $currentTotalSalary,
            'payroll_cost_change' => $payrollChange,
            'average_salary' => $avgSalary,
            'employees_paid' => $employeesPaid,
        ];
    }

    private function getProjectKpis(array $filteredEmployeeIds): array
    {
        $activeProjects = DB::table('projects')
            ->whereIn('status', [ProjectStatus::ACTIVE->value, ProjectStatus::ON_HOLD->value])
            ->count();

        $tasksDone = DB::table('project_tasks')
            ->whereIn('assignee_id', $filteredEmployeeIds)
            ->where('status', 'done')
            ->whereBetween('updated_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->count();

        return [
            'active_projects' => $activeProjects,
            'tasks_completed_this_month' => $tasksDone,
        ];
    }

    private function getLeaveKpis(array $filteredEmployeeIds, int $totalEmployees, Carbon $start, Carbon $end): array
    {
        $onLeaveToday = DB::table('leave_requests')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->where('status', 'approved')
            ->where('start_date', '<=', now()->toDateString())
            ->where('end_date', '>=', now()->toDateString())
            ->count();

        $totalLeaveDays = DB::table('leave_requests')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->where('status', 'approved')
            ->whereBetween('start_date', [$start->toDateString(), $end->toDateString()])
            ->sum('total_days');

        $leaveUtilization = $totalEmployees > 0
            ? round(($totalLeaveDays / ($totalEmployees * 22)) * 100, 1) // Assuming 22 working days
            : 0;

        return [
            'on_leave_today' => $onLeaveToday,
            'leave_utilization' => $leaveUtilization,
        ];
    }

    private function getTrendData(array $filteredEmployeeIds, Carbon $start, Carbon $end): array
    {
        $attMonth = SqlCompat::monthExpression('date');
        $payrollMonth = SqlCompat::monthExpression('payrolls.salary_month');

        $attendanceTrend = DB::table('attendances')
            ->whereIn('staff_member_id', $filteredEmployeeIds)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw("
                {$attMonth} as month_key,
                COUNT(*) as total_records,
                COUNT(CASE WHEN status IN ('present', 'late', 'half_day') THEN 1 END) as attended_records
            ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->keyBy('month_key');

        $deductionTrend = DB::table('payroll_details')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
            ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
            ->whereBetween('payrolls.salary_month', [$start->toDateString(), $end->toDateString()])
            ->selectRaw("
                {$payrollMonth} as month_key,
                COALESCE(SUM(payroll_details.deduction_amount), 0) as total_deductions
            ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->keyBy('month_key');

        $attendanceVsDeductionTrend = [];
        $monthlyHrCost = [];
        $cursor = $start->copy()->startOfMonth();

        $monthlyCostData = DB::table('payroll_details')
            ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
            ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
            ->whereBetween('payrolls.salary_month', [$start->toDateString(), $end->toDateString()])
            ->selectRaw("
                {$payrollMonth} as month_key,
                COALESCE(SUM(payroll_details.final_salary), 0) as salary,
                COALESCE(SUM(payroll_details.pph21_amount), 0) as tax,
                COALESCE(SUM(
                    payroll_details.bpjs_tk_employee + payroll_details.bpjs_tk_employer +
                    payroll_details.bpjs_kes_employee + payroll_details.bpjs_kes_employer
                ), 0) as bpjs,
                COALESCE(SUM(payroll_details.deduction_amount), 0) as deductions
            ")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->keyBy('month_key');

        while ($cursor->lte($end)) {
            $key = $cursor->format('Y-m');
            $label = $cursor->format('M Y');

            $att = $attendanceTrend->get($key);
            $ded = $deductionTrend->get($key);
            $row = $monthlyCostData->get($key);

            $monthAttendanceRate = ($att && $att->total_records > 0)
                ? round(($att->attended_records / $att->total_records) * 100, 1)
                : 0;

            $attendanceVsDeductionTrend[] = [
                'month' => $label,
                'attendance_rate' => $monthAttendanceRate,
                'total_deductions' => round((float) ($ded->total_deductions ?? 0), 2),
            ];

            $monthlyHrCost[] = [
                'month' => $label,
                'salary' => round((float) ($row->salary ?? 0), 2),
                'tax' => round((float) ($row->tax ?? 0), 2),
                'bpjs' => round((float) ($row->bpjs ?? 0), 2),
                'deductions' => round((float) ($row->deductions ?? 0), 2),
            ];

            $cursor->addMonth();
        }

        return [
            'attendance_vs_deduction_trend' => $attendanceVsDeductionTrend,
            'monthly_hr_cost' => $monthlyHrCost,
        ];
    }

    // ─── Gap-fill Analytics Methods (from spec audit) ─────────────────

    public function getWorkforceDemographicsEndpoint(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'workforce_demographics_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);

            return [
                'period' => ['start' => $parsed['start']->toDateString(), 'end' => $parsed['end']->toDateString(), 'label' => $parsed['label']],
                ...$this->getWorkforceDemographics($filteredEmployeeIds),
            ];
        });
    }

    public function getAttendanceCorrectionFrequency(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'correction_frequency_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);
            $startDate = $parsed['start']->toDateString();
            $endDate = $parsed['end']->toDateString();
            $month = SqlCompat::monthExpression('created_at');

            $correctionTrend = DB::table('attendance_corrections')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('created_at', [$parsed['start'], $parsed['end']->copy()->endOfDay()])
                ->selectRaw("
                    {$month} as month_key,
                    COUNT(*) as total,
                    COUNT(CASE WHEN status = 'approved' THEN 1 END) as approved,
                    COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rejected,
                    COUNT(CASE WHEN status = 'pending' THEN 1 END) as pending
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(function ($row) {
                    $approvalRate = $row->total > 0
                        ? round(($row->approved / $row->total) * 100, 1)
                        : 0;

                    return [
                        'month' => Carbon::parse($row->month_key.'-01')->format('M Y'),
                        'total' => (int) $row->total,
                        'approved' => (int) $row->approved,
                        'rejected' => (int) $row->rejected,
                        'pending' => (int) $row->pending,
                        'approval_rate' => $approvalRate,
                    ];
                })
                ->values()
                ->all();

            $topRequesters = DB::table('attendance_corrections')
                ->join('staff_member_profiles', 'staff_member_profiles.id', '=', 'attendance_corrections.staff_member_id')
                ->join('users', 'users.id', '=', 'staff_member_profiles.user_id')
                ->whereIn('attendance_corrections.staff_member_id', $filteredEmployeeIds)
                ->whereBetween('attendance_corrections.created_at', [$parsed['start'], $parsed['end']->copy()->endOfDay()])
                ->groupBy('attendance_corrections.staff_member_id', 'users.name', 'staff_member_profiles.code')
                ->selectRaw('attendance_corrections.staff_member_id, users.name, staff_member_profiles.code, COUNT(*) as correction_count')
                ->orderByDesc('correction_count')
                ->limit(10)
                ->get()
                ->map(fn ($r) => [
                    'employee_name' => $r->name,
                    'employee_code' => $r->code,
                    'correction_count' => (int) $r->correction_count,
                ])
                ->values()
                ->all();

            return [
                'period' => ['start' => $startDate, 'end' => $endDate, 'label' => $parsed['label']],
                'correction_trend' => $correctionTrend,
                'top_requesters' => $topRequesters,
            ];
        });
    }

    public function getLeaveApprovalTurnaround(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'leave_turnaround_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);
            $startDate = $parsed['start']->toDateString();
            $endDate = $parsed['end']->toDateString();
            $month = SqlCompat::monthExpression('start_date');
            $hours = SqlCompat::elapsedHoursExpression('created_at', 'updated_at');

            $turnaroundByMonth = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$startDate, $endDate])
                ->whereIn('status', ['approved', 'rejected'])
                ->whereNotNull('updated_at')
                ->selectRaw("
                    {$month} as month_key,
                    ROUND(AVG({$hours}), 1) as avg_hours,
                    MIN({$hours}) as min_hours,
                    MAX({$hours}) as max_hours,
                    COUNT(*) as total_processed
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'avg_hours' => (float) $r->avg_hours,
                    'min_hours' => (int) $r->min_hours,
                    'max_hours' => (int) $r->max_hours,
                    'total_processed' => (int) $r->total_processed,
                ])
                ->values()
                ->all();

            return [
                'period' => ['start' => $startDate, 'end' => $endDate, 'label' => $parsed['label']],
                'turnaround_by_month' => $turnaroundByMonth,
            ];
        });
    }

    public function getLeaveTypeDistribution(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'leave_type_dist_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);
            $startDate = $parsed['start']->toDateString();
            $endDate = $parsed['end']->toDateString();

            $distribution = DB::table('leave_requests')
                ->whereIn('staff_member_id', $filteredEmployeeIds)
                ->whereBetween('start_date', [$startDate, $endDate])
                ->selectRaw('leave_type, COUNT(*) as count, COALESCE(SUM(total_days), 0) as total_days')
                ->groupBy('leave_type')
                ->orderByDesc('count')
                ->get()
                ->map(fn ($r) => [
                    'type' => $r->leave_type,
                    'count' => (int) $r->count,
                    'total_days' => (int) $r->total_days,
                ])
                ->values()
                ->all();

            return [
                'period' => ['start' => $startDate, 'end' => $endDate, 'label' => $parsed['label']],
                'distribution' => $distribution,
            ];
        });
    }

    public function getPayrollCostPerEmployee(string $period, ?string $department): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'payroll_cost_per_emp_'.md5(json_encode([$period, $department])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $department) {
            $filteredEmployeeIds = $this->getFilteredEmployeeIds($department, null);
            $startDate = $parsed['start']->toDateString();
            $endDate = $parsed['end']->toDateString();
            $month = SqlCompat::monthExpression('payrolls.salary_month');

            $costPerEmployee = DB::table('payroll_details')
                ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
                ->whereIn('payroll_details.staff_member_id', $filteredEmployeeIds)
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereBetween('payrolls.salary_month', [$startDate, $endDate])
                ->selectRaw("
                    {$month} as month_key,
                    COALESCE(SUM(payroll_details.final_salary), 0) as total_cost,
                    COUNT(DISTINCT payroll_details.staff_member_id) as employee_count,
                    ROUND(COALESCE(SUM(payroll_details.final_salary), 0) * 1.0 / NULLIF(COUNT(DISTINCT payroll_details.staff_member_id), 0), 2) as cost_per_employee
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'total_cost' => round((float) $r->total_cost, 2),
                    'employee_count' => (int) $r->employee_count,
                    'cost_per_employee' => round((float) $r->cost_per_employee, 2),
                ])
                ->values()
                ->all();

            return [
                'period' => ['start' => $startDate, 'end' => $endDate, 'label' => $parsed['label']],
                'cost_per_employee_trend' => $costPerEmployee,
            ];
        });
    }

    public function getPayrollProcessingTime(string $period): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'payroll_processing_time_'.md5($period).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed) {
            $startDate = $parsed['start']->toDateString();
            $endDate = $parsed['end']->toDateString();
            $month = SqlCompat::monthExpression('payrolls.salary_month');
            $hours = SqlCompat::elapsedHoursExpression('payrolls.created_at', 'approval_completion.approved_at');
            $approvalCompletion = DB::table('payroll_approvals')
                ->where('status', 'approved')
                ->whereNotNull('approved_at')
                ->groupBy('payroll_id')
                ->selectRaw('payroll_id, MAX(approved_at) as approved_at');

            $processingTime = DB::table('payrolls')
                ->joinSub($approvalCompletion, 'approval_completion', function ($join) {
                    $join->on('approval_completion.payroll_id', '=', 'payrolls.id');
                })
                ->whereIn('payrolls.status', [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value])
                ->whereBetween('payrolls.salary_month', [$startDate, $endDate])
                ->selectRaw("
                    {$month} as month_key,
                    ROUND(AVG({$hours}), 1) as avg_hours_to_approve,
                    COUNT(*) as total_payrolls
                ")
                ->groupBy('month_key')
                ->orderBy('month_key')
                ->get()
                ->map(fn ($r) => [
                    'month' => Carbon::parse($r->month_key.'-01')->format('M Y'),
                    'avg_hours_to_approve' => (float) $r->avg_hours_to_approve,
                    'total_payrolls' => (int) $r->total_payrolls,
                ])
                ->values()
                ->all();

            return [
                'period' => ['start' => $startDate, 'end' => $endDate, 'label' => $parsed['label']],
                'processing_time_trend' => $processingTime,
            ];
        });
    }

    public function getProjectResourceUtilization(string $period, ?int $teamId): array
    {
        $parsed = $this->parsePeriod($period);
        $cacheKey = CacheConstants::CACHE_KEY_ANALYTICS_PREFIX.'project_resource_util_'.md5(json_encode([$period, $teamId])).'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($parsed, $teamId) {
            $startDate = $parsed['start']->toDateString();
            $endDate = $parsed['end']->toDateString();

            $query = DB::table('teams')
                ->where('teams.status', 'active')
                ->when($teamId, fn ($q) => $q->where('teams.id', $teamId))
                ->leftJoin('team_members', function ($join) {
                    $join->on('team_members.team_id', '=', 'teams.id')
                        ->whereNull('team_members.left_at');
                })
                // A task counts for a period when it was created by the period end
                // and had not finished before the period began.
                ->leftJoin('project_tasks', function ($join) use ($startDate, $endDate) {
                    $join->on('project_tasks.assignee_id', '=', 'team_members.staff_member_id')
                        ->where('project_tasks.created_at', '<=', $endDate.' 23:59:59')
                        ->where(function ($q) use ($startDate) {
                            $q->whereNull('project_tasks.due_date')
                                ->orWhere('project_tasks.due_date', '>=', $startDate);
                        });
                })
                ->groupBy('teams.id', 'teams.name')
                // Teams with no active members are not utilizable; hide them
                // instead of reporting a phantom 0% row.
                ->havingRaw('COUNT(DISTINCT team_members.staff_member_id) > 0')
                ->selectRaw('
                    teams.name as team_name,
                    COUNT(DISTINCT team_members.staff_member_id) as total_members,
                    COUNT(DISTINCT CASE WHEN project_tasks.id IS NOT NULL THEN team_members.staff_member_id END) as members_with_tasks,
                    COUNT(project_tasks.id) as total_tasks,
                    ROUND(
                        COUNT(DISTINCT CASE WHEN project_tasks.id IS NOT NULL THEN team_members.staff_member_id END)
                        * 100.0 / COUNT(DISTINCT team_members.staff_member_id), 1
                    ) as utilization_rate
                ')
                ->orderByDesc('utilization_rate')
                ->get()
                ->map(fn ($r) => [
                    'team_name' => $r->team_name,
                    'total_members' => (int) $r->total_members,
                    'members_with_tasks' => (int) $r->members_with_tasks,
                    'total_tasks' => (int) $r->total_tasks,
                    'utilization_rate' => (float) $r->utilization_rate,
                ])
                ->values()
                ->all();

            return [
                'period' => ['start' => $startDate, 'end' => $endDate, 'label' => $parsed['label']],
                'team_utilization' => $query,
            ];
        });
    }

    private function getTeamPerformanceData(Carbon $start, Carbon $end, ?string $department, ?int $teamId): array
    {
        // Per-member aggregates first, so attendance and task rows cannot multiply each other.
        $attendanceStats = DB::table('attendances')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->groupBy('staff_member_id')
            ->selectRaw("
                staff_member_id,
                COUNT(*) as total_attendances,
                COUNT(CASE WHEN status IN ('present', 'late', 'half_day') THEN 1 END) as attended_attendances
            ");

        // Bounded by the report window so the aggregate does not scan every task
        // ever created. A task counts when created by the window end and had not
        // finished before the period began (matching getProjectResourceUtilization).
        $taskStats = DB::table('project_tasks')
            ->whereIn('status', ['todo', 'in_progress', 'review', 'done'])
            ->whereNotNull('assignee_id')
            ->where('created_at', '<=', $end->copy()->endOfDay()->toDateTimeString())
            ->where(function ($q) use ($start) {
                $q->whereNull('due_date')
                    ->orWhere('due_date', '>=', $start->toDateString());
            })
            ->groupBy('assignee_id')
            ->selectRaw("
                assignee_id,
                COUNT(*) as total_tasks,
                COUNT(CASE WHEN status = 'done' THEN 1 END) as completed_tasks
            ");

        return DB::table('teams')
            ->where('teams.status', 'active')
            ->when($department, function ($q) use ($department) {
                $q->where('teams.department', $department);
            })
            ->when($teamId, function ($q) use ($teamId) {
                $q->where('teams.id', $teamId);
            })
            ->leftJoin('team_members', function ($join) {
                $join->on('team_members.team_id', '=', 'teams.id')
                    ->whereNull('team_members.left_at');
            })
            ->leftJoinSub($attendanceStats, 'attendance_stats', function ($join) {
                $join->on('attendance_stats.staff_member_id', '=', 'team_members.staff_member_id');
            })
            ->leftJoinSub($taskStats, 'task_stats', function ($join) {
                $join->on('task_stats.assignee_id', '=', 'team_members.staff_member_id');
            })
            ->groupBy('teams.id', 'teams.name')
            ->selectRaw('
                teams.name as team_name,
                COUNT(DISTINCT team_members.staff_member_id) as member_count,
                CASE
                    WHEN COALESCE(SUM(attendance_stats.total_attendances), 0) > 0
                    THEN ROUND(
                        SUM(attendance_stats.attended_attendances) * 100.0
                        / SUM(attendance_stats.total_attendances), 1
                    )
                    ELSE 0
                END as attendance_rate,
                CASE
                    WHEN COALESCE(SUM(task_stats.total_tasks), 0) > 0
                    THEN ROUND(
                        SUM(task_stats.completed_tasks) * 100.0
                        / SUM(task_stats.total_tasks), 1
                    )
                    ELSE 0
                END as task_completion_rate
            ')
            ->orderBy('attendance_rate', 'desc')
            ->get()
            ->map(fn ($t) => [
                'team_name' => $t->team_name,
                'member_count' => (int) $t->member_count,
                'attendance_rate' => (float) $t->attendance_rate,
                'task_completion_rate' => (float) $t->task_completion_rate,
            ])
            ->toArray();
    }
}
