<?php

namespace App\Services\Payroll;

use App\Exceptions\PayrollStateException;
use App\Interfaces\PayrollReadinessRepositoryInterface;
use App\Models\AttendancePeriod;
use App\Models\PayrollSetting;
use App\Services\Attendance\AttendancePeriodService;
use Carbon\Carbon;

class PayrollReadinessService
{
    public function __construct(
        private readonly PayrollReadinessRepositoryInterface $repository,
        private readonly PayrollReadinessEmployeeEvaluationService $evaluationService,
        private readonly AttendancePeriodService $attendancePeriodService,
        private readonly TaxCalculationService $taxCalculationService,
    ) {}

    public function getGenerateReadiness(string $salaryMonth, ?int $companyId = null): array
    {
        $month = Carbon::parse($salaryMonth.'-01');

        return $this->buildGenerateReadiness($month, $companyId);
    }

    public function getReadinessDashboard(string $salaryMonth, ?int $companyId = null): array
    {
        $month = Carbon::parse($salaryMonth.'-01');
        $readiness = $this->buildGenerateReadiness($month, $companyId);

        $activeEmployeeIds = $this->repository->activeEmployeeIds();
        $employeeRowsPayload = $this->buildEmployeeReadinessRows($month, $activeEmployeeIds);
        $rows = $this->sortRows($employeeRowsPayload['rows']);

        $summary = [
            'total_employees' => count($rows),
            'ready_employees' => count(array_filter($rows, fn ($row) => $row['status'] === 'ready')),
            'warning_employees' => count(array_filter($rows, fn ($row) => $row['status'] === 'warning')),
            'blocked_employees' => count(array_filter($rows, fn ($row) => $row['status'] === 'blocked')),
            'employees_with_attendance' => (int) ($readiness['meta']['active_employees_with_attendance_count'] ?? 0),
        ];

        $bpjsValidation = $this->taxCalculationService->validateBpjsRates($month->format('Y-m'));

        return [
            'salary_month' => (string) ($readiness['meta']['salary_month'] ?? $month->format('Y-m')),
            'attendance_period' => [
                'id' => (int) ($readiness['meta']['attendance_period_id'] ?? 0),
                'status' => (string) ($readiness['meta']['attendance_period_status'] ?? ''),
                'cutoff_day' => (int) ($readiness['meta']['cutoff_day'] ?? 0),
                'cutoff_date' => (string) ($readiness['meta']['cutoff_date'] ?? ''),
            ],
            'generation' => [
                'can_generate' => (bool) ($readiness['can_generate'] ?? false),
                'reason_code' => (string) ($readiness['reason_code'] ?? 'unknown'),
                'message' => (string) ($readiness['message'] ?? ''),
            ],
            'bpjs_validation' => [
                'is_valid' => $bpjsValidation['is_valid'],
                'warnings' => $bpjsValidation['warnings'],
            ],
            'summary' => $summary,
            'employees' => $rows,
            'blocked_reasons' => $employeeRowsPayload['blocked_reasons'],
            'warning_flags' => $employeeRowsPayload['warning_flags'],
        ];
    }

    public function getReadinessTeamSummary(string $salaryMonth, ?int $companyId = null): array
    {
        $dashboard = $this->getReadinessDashboard($salaryMonth, $companyId);
        $employees = $dashboard['employees'] ?? [];

        $grouped = [];
        $unassigned = ['total' => 0, 'ready' => 0, 'warning' => 0, 'blocked' => 0, 'covered_days' => 0, 'scheduled_days' => 0];

        foreach ($employees as $employee) {
            $teamName = $employee['team_name'] ?? null;
            $status = $employee['status'] ?? 'ready';
            $coveredDays = (int) ($employee['metrics']['covered_days'] ?? 0);
            $scheduledDays = (int) ($employee['metrics']['scheduled_working_days'] ?? 0);

            if ($teamName === null || $teamName === '') {
                $unassigned['total']++;
                $unassigned[$status] = ($unassigned[$status] ?? 0) + 1;
                $unassigned['covered_days'] += $coveredDays;
                $unassigned['scheduled_days'] += $scheduledDays;
            } else {
                if (! isset($grouped[$teamName])) {
                    $grouped[$teamName] = ['total' => 0, 'ready' => 0, 'warning' => 0, 'blocked' => 0, 'covered_days' => 0, 'scheduled_days' => 0];
                }

                $grouped[$teamName]['total']++;
                $grouped[$teamName][$status] = ($grouped[$teamName][$status] ?? 0) + 1;
                $grouped[$teamName]['covered_days'] += $coveredDays;
                $grouped[$teamName]['scheduled_days'] += $scheduledDays;
            }
        }

        $teams = [];
        foreach ($grouped as $teamName => $data) {
            $teams[] = [
                'team_name' => $teamName,
                'total' => $data['total'],
                'ready' => $data['ready'],
                'warning' => $data['warning'],
                'blocked' => $data['blocked'],
                'coverage_pct' => $data['scheduled_days'] > 0
                    ? round(($data['covered_days'] / $data['scheduled_days']) * 100, 1)
                    : 0,
            ];
        }

        usort($teams, fn (array $a, array $b) => strcmp($a['team_name'], $b['team_name']));

        return [
            'salary_month' => $dashboard['salary_month'],
            'teams' => $teams,
            'unassigned' => [
                'total' => $unassigned['total'],
                'ready' => $unassigned['ready'],
                'warning' => $unassigned['warning'],
                'blocked' => $unassigned['blocked'],
                'coverage_pct' => $unassigned['scheduled_days'] > 0
                    ? round(($unassigned['covered_days'] / $unassigned['scheduled_days']) * 100, 1)
                    : 0,
            ],
        ];
    }

    private function sortRows(array $rows): array
    {
        usort($rows, function (array $left, array $right) {
            $priority = ['blocked' => 0, 'warning' => 1, 'ready' => 2];

            $leftPriority = $priority[$left['status']] ?? 3;
            $rightPriority = $priority[$right['status']] ?? 3;

            if ($leftPriority === $rightPriority) {
                return strcmp((string) ($left['employee_name'] ?? ''), (string) ($right['employee_name'] ?? ''));
            }

            return $leftPriority <=> $rightPriority;
        });

        return $rows;
    }

    private function buildGenerateReadiness(Carbon $month, ?int $companyId = null): array
    {
        $settings = PayrollSetting::current();
        $monthLabel = $month->translatedFormat('F Y');
        $currentMonth = now()->copy()->startOfMonth();
        $attendancePeriod = $this->attendancePeriodService->ensurePeriodForMonth(
            $month,
            (int) $settings->attendance_cutoff_day
        );
        $this->attendancePeriodService->transitionOpenPeriodsToReview(now());
        $attendancePeriod = $attendancePeriod->fresh();
        $cutoffDate = $month->copy()->day(
            min((int) $settings->attendance_cutoff_day, $month->copy()->endOfMonth()->day)
        );

        $basePayload = [
            'salary_month' => $month->format('Y-m'),
            'cutoff_day' => (int) $settings->attendance_cutoff_day,
            'cutoff_date' => $cutoffDate->toDateString(),
            'attendance_period_id' => $attendancePeriod->id,
            'attendance_period_status' => $attendancePeriod->status,
        ];

        $existingPayroll = $this->repository->findExistingPayrollForMonth($month, $companyId);

        if ($existingPayroll) {
            return [
                'can_generate' => false,
                'reason_code' => 'duplicate_period',
                'message' => sprintf('Payroll for %s already exists.', $monthLabel),
                'meta' => [
                    ...$basePayload,
                    'existing_payroll_id' => $existingPayroll->id,
                    'existing_status' => $existingPayroll->status,
                ],
            ];
        }

        if ($month->greaterThan($currentMonth)) {
            return [
                'can_generate' => false,
                'reason_code' => 'future_month',
                'message' => sprintf(
                    'Payroll for %s cannot be generated yet because it is in the future.',
                    $monthLabel
                ),
                'meta' => $basePayload,
            ];
        }

        if ($month->equalTo($currentMonth) && now()->lt($cutoffDate->copy()->endOfDay())) {
            return [
                'can_generate' => false,
                'reason_code' => 'cutoff_not_reached',
                'message' => sprintf(
                    'Payroll for %s can only be generated after the attendance cut-off date on %s.',
                    $monthLabel,
                    $cutoffDate->translatedFormat('d F Y')
                ),
                'meta' => $basePayload,
            ];
        }

        if ($attendancePeriod->status !== AttendancePeriod::STATUS_REVIEW) {
            return [
                'can_generate' => false,
                'reason_code' => 'period_not_in_review',
                'message' => sprintf(
                    'Attendance period for %s must be in review status before payroll can be generated.',
                    $monthLabel
                ),
                'meta' => $basePayload,
            ];
        }

        $activeEmployeeIds = $this->repository->activeEmployeeIds();
        $employeeIdsWithAttendance = $this->repository->employeeIdsWithAttendance($month);

        $activeEmployeesCount = count($activeEmployeeIds);
        $activeEmployeesWithAttendanceCount = count(array_intersect($activeEmployeeIds, $employeeIdsWithAttendance));

        if ($activeEmployeesCount === 0 || $activeEmployeesWithAttendanceCount === 0) {
            return [
                'can_generate' => false,
                'reason_code' => 'attendance_not_ready',
                'message' => sprintf(
                    'Attendance data for %s is not ready yet. Add attendance records for active employees before generating payroll.',
                    $monthLabel
                ),
                'meta' => [
                    ...$basePayload,
                    'active_employee_count' => $activeEmployeesCount,
                    'active_employees_with_attendance_count' => $activeEmployeesWithAttendanceCount,
                    'staff_member_ids_with_attendance' => $employeeIdsWithAttendance,
                ],
            ];
        }

        $blockedEmployees = $this->collectBlockedEmployees($month, $activeEmployeeIds);
        if (! empty($blockedEmployees['blocked_staff_member_ids'])) {
            return [
                'can_generate' => false,
                'reason_code' => 'employees_blocked',
                'message' => sprintf(
                    'Payroll for %s cannot be generated because some employees are still blocked in readiness checks.',
                    $monthLabel
                ),
                'meta' => [
                    ...$basePayload,
                    'active_employee_count' => $activeEmployeesCount,
                    'active_employees_with_attendance_count' => $activeEmployeesWithAttendanceCount,
                    'staff_member_ids_with_attendance' => $employeeIdsWithAttendance,
                    'blocked_employee_count' => count($blockedEmployees['blocked_staff_member_ids']),
                    'blocked_staff_member_ids' => $blockedEmployees['blocked_staff_member_ids'],
                    'blocked_reasons' => $blockedEmployees['blocked_reasons'],
                ],
            ];
        }

        try {
            $period = $basePayload['salary_month'];
            $facts = BpjsPayrollFacts::load($period);
            $this->taxCalculationService->assertBpjsRates($period, $facts['jkk_class']);
            $employees = $this->repository->loadActiveEmployees(array_intersect($activeEmployeeIds, $employeeIdsWithAttendance));
            foreach ($employees as $employee) {
                BpjsPayrollFacts::forEmployee($facts, $employee->id, (float) $employee->jobInformation?->monthly_salary);
            }
        } catch (PayrollStateException $exception) {
            return [
                'can_generate' => false,
                'reason_code' => 'bpjs_inputs_invalid',
                'message' => $exception->getMessage(),
                'meta' => [
                    ...$basePayload,
                    'active_employee_count' => $activeEmployeesCount,
                    'active_employees_with_attendance_count' => $activeEmployeesWithAttendanceCount,
                    'staff_member_ids_with_attendance' => $employeeIdsWithAttendance,
                ],
            ];
        }

        return [
            'can_generate' => true,
            'reason_code' => 'ready',
            'message' => sprintf('Payroll for %s is ready to be generated.', $monthLabel),
            'meta' => [
                ...$basePayload,
                'active_employee_count' => $activeEmployeesCount,
                'active_employees_with_attendance_count' => $activeEmployeesWithAttendanceCount,
                'staff_member_ids_with_attendance' => $employeeIdsWithAttendance,
            ],
        ];
    }

    private function collectBlockedEmployees(Carbon $month, array $activeEmployeeIds): array
    {
        $payload = $this->buildEmployeeReadinessRows($month, $activeEmployeeIds);

        return [
            'blocked_staff_member_ids' => $payload['blocked_staff_member_ids'],
            'blocked_reasons' => $payload['blocked_reasons'],
        ];
    }

    private function buildEmployeeReadinessRows(Carbon $month, array $activeEmployeeIds): array
    {
        $buckets = $this->evaluationService->initializeReadinessBuckets();
        $blockedReasons = $buckets['blocked_reasons'];
        $warningFlags = $buckets['warning_flags'];

        if (empty($activeEmployeeIds)) {
            return $this->evaluationService->buildEmptyReadinessRowsPayload($blockedReasons, $warningFlags);
        }

        $startDate = $month->copy()->startOfMonth();
        $endDate = $month->copy()->endOfMonth();
        $employees = $this->repository->loadActiveEmployees($activeEmployeeIds);

        if ($employees->isEmpty()) {
            return $this->evaluationService->buildEmptyReadinessRowsPayload($blockedReasons, $warningFlags);
        }

        $employeeIds = $employees->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $lookups = [
            'attendance_date_lookup_by_employee' => $this->repository->getAttendanceDateLookup($employeeIds, $startDate, $endDate),
            'pending_lookup' => $this->repository->getPendingLeaveLookup($employeeIds, $startDate, $endDate),
            'sick_proof_lookup' => $this->repository->getSickProofLookup($employeeIds, $startDate, $endDate),
            'mismatch_lookup' => $this->repository->getMismatchLookup($employeeIds, $startDate, $endDate),
            'approved_leaves_by_employee' => $this->repository->getApprovedLeavesLookup($employeeIds, $startDate, $endDate),
            'entitlements_by_employment_type' => $this->repository->getEntitlementsLookup($employees),
            'holiday_calendars' => $this->repository->getHolidayCalendarsLookup($startDate, $endDate),
        ];

        $rows = [];
        $blockedEmployeeIds = [];

        foreach ($employees as $employee) {
            $employeeReadiness = $this->evaluationService->buildEmployeeReadinessRow($employee, $startDate, $endDate, $lookups);

            $rows[] = $employeeReadiness['row'];

            if ($employeeReadiness['status'] === 'blocked') {
                $blockedEmployeeIds[] = $employeeReadiness['staff_member_id'];
            }

            $this->evaluationService->appendReadinessEmployeeBuckets(
                $employeeReadiness['staff_member_id'],
                $employeeReadiness['blocker_reasons'],
                $employeeReadiness['warning_flags'],
                $blockedReasons,
                $warningFlags
            );
        }

        $normalized = $this->evaluationService->normalizeReadinessBuckets($blockedEmployeeIds, $blockedReasons, $warningFlags);

        return [
            'rows' => $rows,
            'blocked_staff_member_ids' => $normalized['blocked_staff_member_ids'],
            'blocked_reasons' => $normalized['blocked_reasons'],
            'warning_flags' => $normalized['warning_flags'],
        ];
    }
}
