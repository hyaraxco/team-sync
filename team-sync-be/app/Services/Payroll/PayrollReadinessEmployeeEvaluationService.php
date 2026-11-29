<?php

namespace App\Services\Payroll;

use App\Models\HolidayCalendar;
use App\Models\LeaveEntitlement;
use App\Models\LeaveRequest;
use App\Models\StaffMemberProfile;
use App\Services\Attendance\AttendanceClassifier;
use App\Support\AttendanceHelper;
use Carbon\Carbon;
use Illuminate\Support\Collection as SupportCollection;

class PayrollReadinessEmployeeEvaluationService
{
    private const HIGH_LATE_TREND_RATIO = 0.2;

    private const HIGH_HALF_DAY_TREND_RATIO = 0.1;

    public function __construct(private readonly AttendanceClassifier $attendanceClassifier) {}

    public function initializeReadinessBuckets(): array
    {
        return [
            'blocked_reasons' => [
                'pending_leave_approval' => [],
                'sick_proof_unresolved' => [],
                'missing_attendance_or_valid_leave' => [],
                'invalid_leave_entitlement' => [],
            ],
            'warning_flags' => [
                'absent_pct_threshold_reached' => [],
                'unresolved_policy_mismatch' => [],
                'high_late_trend' => [],
                'high_half_day_trend' => [],
            ],
        ];
    }

    public function buildEmptyReadinessRowsPayload(array $blockedReasons, array $warningFlags): array
    {
        return [
            'rows' => [],
            'blocked_staff_member_ids' => [],
            'blocked_reasons' => $blockedReasons,
            'warning_flags' => $warningFlags,
        ];
    }

    public function buildEmployeeReadinessRow(StaffMemberProfile $employee, Carbon $startDate, Carbon $endDate, array $lookups): array
    {
        $employeeId = (int) $employee->id;
        $employmentType = AttendanceHelper::normalizeEmploymentType((string) ($employee->jobInformation?->employment_type ?? 'full_time'));

        $scheduledWeekdays = $this->resolveScheduledWeekdays($employee, $employmentType);
        $scheduledDateLookup = $this->resolveScheduledDateLookup($scheduledWeekdays, $startDate, $endDate);
        $holidayDateLookup = $this->resolveHolidayDateLookup(
            $lookups['holiday_calendars'],
            $employmentType,
            $scheduledDateLookup
        );
        $scheduledWorkingDateLookup = array_diff_key($scheduledDateLookup, $holidayDateLookup);

        $attendanceDateLookup = array_intersect_key(
            (array) ($lookups['attendance_date_lookup_by_employee']->get($employeeId, [])),
            $scheduledWorkingDateLookup
        );

        [$validLeaveCoverageDateLookup, $invalidLeaveCount] = $this->resolveLeaveCoverageAndInvalidCountForEmployee(
            $lookups['approved_leaves_by_employee']->get($employeeId, collect()),
            $lookups['entitlements_by_employment_type']->get($employmentType, collect()),
            $scheduledWorkingDateLookup,
            $startDate,
            $endDate
        );

        $coveredDateLookup = $attendanceDateLookup + $validLeaveCoverageDateLookup;
        $noCoverageDays = max(0, count($scheduledWorkingDateLookup) - count($coveredDateLookup));

        $employeeBlockedReasons = [];

        if (isset($lookups['pending_lookup'][$employeeId])) {
            $employeeBlockedReasons[] = 'pending_leave_approval';
        }

        if (isset($lookups['sick_proof_lookup'][$employeeId])) {
            $employeeBlockedReasons[] = 'sick_proof_unresolved';
        }

        if ($noCoverageDays > 0) {
            $employeeBlockedReasons[] = 'missing_attendance_or_valid_leave';
        }

        if ($invalidLeaveCount > 0) {
            $employeeBlockedReasons[] = 'invalid_leave_entitlement';
        }

        $fairnessSummary = $this->attendanceClassifier->summarizePeriod(
            $employeeId,
            $startDate,
            $endDate
        );

        $employeeWarningFlags = $this->resolveReadinessWarningFlags(
            $fairnessSummary,
            isset($lookups['mismatch_lookup'][$employeeId])
        );

        $status = ! empty($employeeBlockedReasons)
            ? 'blocked'
            : (! empty($employeeWarningFlags) ? 'warning' : 'ready');

        $attendanceSearch = $employee->code ?: ($employee->user?->name ?? '');
        $query = http_build_query([
            'search' => $attendanceSearch,
            'date' => $startDate->toDateString(),
        ]);

        return [
            'row' => [
                'staff_member_id' => $employeeId,
                'employee_code' => $employee->code,
                'employee_name' => $employee->user?->name ?? 'Unknown employee',
                'team_name' => $employee->jobInformation?->team?->name,
                'status' => $status,
                'blocker_reasons' => array_values($employeeBlockedReasons),
                'warning_flags' => array_values($employeeWarningFlags),
                'metrics' => [
                    'scheduled_working_days' => count($scheduledWorkingDateLookup),
                    'covered_days' => count($coveredDateLookup),
                    'no_coverage_days' => $noCoverageDays,
                    'present_days' => (int) ($fairnessSummary['present_days'] ?? 0),
                    'late_days' => (int) ($fairnessSummary['late_days'] ?? 0),
                    'half_day_count' => (int) ($fairnessSummary['half_day_count'] ?? 0),
                    'paid_leave_days' => (int) ($fairnessSummary['paid_leave_days'] ?? 0),
                    'unpaid_leave_days' => (int) ($fairnessSummary['unpaid_leave_days'] ?? 0),
                    'absent_days' => (int) ($fairnessSummary['absent_days'] ?? 0),
                    'invalid_leave_count' => $invalidLeaveCount,
                ],
                'attendance_workspace_url' => '/admin/attendances'.($query ? '?'.$query : ''),
            ],
            'status' => $status,
            'staff_member_id' => $employeeId,
            'blocker_reasons' => array_values($employeeBlockedReasons),
            'warning_flags' => array_values($employeeWarningFlags),
        ];
    }

    public function appendReadinessEmployeeBuckets(
        int $employeeId,
        array $employeeBlockedReasons,
        array $employeeWarningFlags,
        array &$blockedReasons,
        array &$warningFlags
    ): void {
        foreach ($employeeBlockedReasons as $reason) {
            if (! array_key_exists($reason, $blockedReasons)) {
                continue;
            }

            $blockedReasons[$reason][] = $employeeId;
        }

        foreach ($employeeWarningFlags as $flag) {
            if (! array_key_exists($flag, $warningFlags)) {
                continue;
            }

            $warningFlags[$flag][] = $employeeId;
        }
    }

    public function normalizeReadinessBuckets(array $blockedEmployeeIds, array $blockedReasons, array $warningFlags): array
    {
        $normalizedBlockedEmployeeIds = array_values(array_unique($blockedEmployeeIds));
        sort($normalizedBlockedEmployeeIds);

        foreach ($blockedReasons as $reason => $employeeIdList) {
            $blockedReasons[$reason] = array_values(array_unique($employeeIdList));
            sort($blockedReasons[$reason]);
        }

        foreach ($warningFlags as $flag => $employeeIdList) {
            $warningFlags[$flag] = array_values(array_unique($employeeIdList));
            sort($warningFlags[$flag]);
        }

        return [
            'blocked_staff_member_ids' => $normalizedBlockedEmployeeIds,
            'blocked_reasons' => $blockedReasons,
            'warning_flags' => $warningFlags,
        ];
    }

    public function resolveScheduledWeekdays(StaffMemberProfile $employee, string $employmentType): array
    {
        $policyWeekdays = $employee->jobInformation?->attendancePolicy?->default_working_weekdays;

        if (is_array($policyWeekdays) && ! empty($policyWeekdays)) {
            return array_values(array_map(fn ($day) => strtolower((string) $day), $policyWeekdays));
        }

        return AttendanceHelper::DEFAULT_WORKING_WEEKDAYS_BY_EMPLOYMENT_TYPE[$employmentType]
            ?? AttendanceHelper::DEFAULT_WORKING_WEEKDAYS_BY_EMPLOYMENT_TYPE['full_time'];
    }

    public function resolveScheduledDateLookup(array $scheduledWeekdays, Carbon $startDate, Carbon $endDate): array
    {
        $weekdaysLookup = array_fill_keys($scheduledWeekdays, true);
        $lookup = [];

        $cursor = $startDate->copy();
        while ($cursor->lte($endDate)) {
            $weekday = strtolower($cursor->englishDayOfWeek);
            if (isset($weekdaysLookup[$weekday])) {
                $lookup[$cursor->toDateString()] = true;
            }
            $cursor->addDay();
        }

        return $lookup;
    }

    public function resolveHolidayDateLookup(SupportCollection $holidayCalendars, string $employmentType, array $scheduledDateLookup): array
    {
        if (empty($scheduledDateLookup) || $holidayCalendars->isEmpty()) {
            return [];
        }

        $holidayLookup = [];

        foreach ($holidayCalendars as $holiday) {
            /** @var HolidayCalendar $holiday */
            $dateKey = $holiday->date ? Carbon::parse($holiday->date)->toDateString() : null;

            if (! $dateKey || ! isset($scheduledDateLookup[$dateKey])) {
                continue;
            }

            $appliesTo = $holiday->applies_to;
            if ($appliesTo === null || (is_array($appliesTo) && in_array($employmentType, $appliesTo, true))) {
                $holidayLookup[$dateKey] = true;
            }
        }

        return $holidayLookup;
    }

    public function resolveLeaveCoverageAndInvalidCountForEmployee(
        SupportCollection $approvedLeaves,
        SupportCollection $entitlementsByLeaveType,
        array $scheduledWorkingDateLookup,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        if (empty($scheduledWorkingDateLookup) || $approvedLeaves->isEmpty()) {
            return [[], 0];
        }

        $validCoverageDateLookup = [];
        $invalidLeaveCount = 0;

        foreach ($approvedLeaves as $leave) {
            /** @var LeaveRequest $leave */
            $leaveStart = Carbon::parse($leave->start_date)->startOfDay();
            $leaveEnd = Carbon::parse($leave->end_date)->endOfDay();

            if ($leaveStart->gt($endDate) || $leaveEnd->lt($startDate)) {
                continue;
            }

            if ($leaveStart->lt($startDate)) {
                $leaveStart = $startDate->copy();
            }

            if ($leaveEnd->gt($endDate)) {
                $leaveEnd = $endDate->copy();
            }

            $leaveCoverageLookup = [];
            $cursor = $leaveStart->copy();

            while ($cursor->lte($leaveEnd)) {
                $dateKey = $cursor->toDateString();
                if (isset($scheduledWorkingDateLookup[$dateKey])) {
                    $leaveCoverageLookup[$dateKey] = true;
                }
                $cursor->addDay();
            }

            if (empty($leaveCoverageLookup)) {
                continue;
            }

            $leaveType = $this->resolveLeaveTypeValue($leave);
            $entitlement = $entitlementsByLeaveType->get($leaveType);
            $leaveWorkingDays = count($leaveCoverageLookup);

            if ($this->isApprovedLeavePayrollValidForReadiness($leave, $entitlement, $leaveWorkingDays)) {
                $validCoverageDateLookup += $leaveCoverageLookup;
            } else {
                $invalidLeaveCount++;
            }
        }

        return [$validCoverageDateLookup, $invalidLeaveCount];
    }

    public function resolveLeaveTypeValue(LeaveRequest $leaveRequest): string
    {
        $leaveType = $leaveRequest->leave_type;

        if ($leaveType instanceof \BackedEnum) {
            return (string) $leaveType->value;
        }

        return (string) $leaveType;
    }

    public function isApprovedLeavePayrollValidForReadiness(
        LeaveRequest $leaveRequest,
        ?LeaveEntitlement $entitlement,
        int $leaveWorkingDays
    ): bool {
        if (! $entitlement || ! $entitlement->is_eligible) {
            return false;
        }

        $leaveType = $this->resolveLeaveTypeValue($leaveRequest);

        if ($leaveType === 'sick_leave' && ! $this->hasApprovedSickProofForReadiness($leaveRequest)) {
            return false;
        }

        if ($leaveType === 'emergency_leave' && trim((string) $leaveRequest->reason) === '') {
            return false;
        }

        if ($entitlement->quota_scope === 'per_occurrence' && $entitlement->quota_days !== null) {
            return $leaveWorkingDays <= (float) $entitlement->quota_days;
        }

        if ($entitlement->quota_scope === 'annual' && $entitlement->quota_days !== null) {
            $requestedDays = (float) ($leaveRequest->total_days ?? $leaveWorkingDays);

            return $requestedDays <= (float) $entitlement->quota_days;
        }

        return true;
    }

    public function hasApprovedSickProofForReadiness(LeaveRequest $leaveRequest): bool
    {
        return $leaveRequest->proof_file_path !== null
            && $leaveRequest->proof_file_name !== null
            && $leaveRequest->proof_mime_type !== null
            && $leaveRequest->proof_size_kb !== null
            && $leaveRequest->proof_uploaded_at !== null
            && $leaveRequest->proof_review_status === 'approved';
    }

    public function resolveReadinessWarningFlags(array $fairnessSummary, bool $hasUnresolvedPolicyMismatch): array
    {
        $warningFlags = collect($fairnessSummary['warning_flags'] ?? [])
            ->filter(fn ($flag) => is_string($flag) && trim($flag) !== '')
            ->values();

        if ($hasUnresolvedPolicyMismatch && ! $warningFlags->contains('unresolved_policy_mismatch')) {
            $warningFlags->push('unresolved_policy_mismatch');
        }

        $effectiveWorkingDays = max(1, (int) ($fairnessSummary['effective_working_days'] ?? 0));
        $lateRatio = ((int) ($fairnessSummary['late_days'] ?? 0)) / $effectiveWorkingDays;
        $halfDayRatio = ((int) ($fairnessSummary['half_day_count'] ?? 0)) / $effectiveWorkingDays;

        if ($lateRatio >= self::HIGH_LATE_TREND_RATIO) {
            $warningFlags->push('high_late_trend');
        }

        if ($halfDayRatio >= self::HIGH_HALF_DAY_TREND_RATIO) {
            $warningFlags->push('high_half_day_trend');
        }

        return $warningFlags->unique()->values()->all();
    }
}
