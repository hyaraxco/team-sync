<?php

namespace App\Services\Payroll;

use App\Interfaces\PayrollReconciliationRepositoryInterface;

class PayrollReconciliationService
{
    private const DEDUCTION_WARNING_RATIO = 0.5;

    public function __construct(private readonly PayrollReconciliationRepositoryInterface $repository) {}

    public function getReconciliation(string $payrollId, array $filters = []): array
    {
        return $this->buildPayload($this->repository->getPayrollData($payrollId), $filters);
    }

    public function resolveReconciliationException(string $payrollId, array $data, ?int $actorId = null): array
    {
        $payroll = $this->repository->getPayrollData($payrollId);
        if ($this->repository->hasResolution((int) $payroll['id'], (int) $data['staff_member_id'], $data['exception_type'])) {
            throw new \Exception('This exception has already been resolved.');
        }

        return $this->repository->createResolution((int) $payroll['id'], $data, $actorId);
    }

    public function getReconciliationResolutions(string $payrollId): array
    {
        return $this->repository->getResolutions($payrollId);
    }

    private function buildPayload(array $payroll, array $filters): array
    {
        $exceptions = [];
        $criticalEmployeeIds = [];
        $warningEmployeeIds = [];

        foreach ($payroll['details'] as $detail) {
            $employeeId = (int) $detail['staff_member_id'];
            $employeeName = $detail['employee_name'] ?? 'Unknown employee';
            $employeeCode = $detail['employee_code'] ?? null;
            $missingBankFields = [];
            foreach (['bank_name', 'account_number', 'account_holder_name'] as $field) {
                $value = $detail[$field] ?? null;
                if (! is_string($value) || trim($value) === '') {
                    $missingBankFields[] = $field;
                }
            }

            if ($missingBankFields !== []) {
                $criticalEmployeeIds[] = $employeeId;
                $exceptions[] = $this->exception($employeeId, $employeeName, $employeeCode, 'critical', 'missing_bank_account', 'Employee bank account information is incomplete.', ['missing_fields' => $missingBankFields]);
            }
            if ((float) $detail['final_salary'] <= 0) {
                $criticalEmployeeIds[] = $employeeId;
                $exceptions[] = $this->exception($employeeId, $employeeName, $employeeCode, 'critical', 'zero_salary', 'Employee final salary is zero or negative after deductions.', [
                    'original_salary' => (float) $detail['original_salary'],
                    'final_salary' => (float) $detail['final_salary'],
                    'deduction_amount' => (float) $detail['deduction_amount'],
                ]);
            }

            $original = (float) $detail['original_salary'];
            $final = (float) $detail['final_salary'];
            if ($original > 0 && $final > 0 && $final < ($original * 0.5)) {
                $warningEmployeeIds[] = $employeeId;
                $exceptions[] = $this->exception($employeeId, $employeeName, $employeeCode, 'warning', 'salary_decrease_anomaly', sprintf('Final salary is only %.1f%% of original salary, which may indicate an anomaly.', ($final / $original) * 100), [
                    'original_salary' => $original,
                    'final_salary' => $final,
                    'ratio' => round($final / $original, 4),
                ]);
            }

            $deduction = (float) $detail['deduction_amount'];
            if ($original > 0) {
                $ratio = ($deduction > 0 ? $deduction : max(0, round($original - $final, 2))) / $original;
                if ($ratio > self::DEDUCTION_WARNING_RATIO) {
                    $warningEmployeeIds[] = $employeeId;
                    $exceptions[] = $this->exception($employeeId, $employeeName, $employeeCode, 'warning', 'excessive_deduction', sprintf('Deduction is %.1f%% of original salary and exceeds the 50%% warning threshold.', $ratio * 100), [
                        'deduction_ratio' => round($ratio, 4),
                        'threshold_ratio' => self::DEDUCTION_WARNING_RATIO,
                    ]);
                }
            }

            foreach (($detail['warning_flags'] ?? []) as $flag) {
                if (! is_string($flag) || trim($flag) === '') {
                    continue;
                }
                $warningEmployeeIds[] = $employeeId;
                $exceptions[] = $this->exception($employeeId, $employeeName, $employeeCode, 'warning', 'attendance_warning_flag', sprintf('Attendance warning flag detected: %s.', ucwords(str_replace('_', ' ', $flag))), ['flag' => $flag]);
            }
        }

        $resolutions = [];
        foreach ($payroll['resolutions'] as $resolution) {
            $resolutions[$resolution['staff_member_id'].'|'.$resolution['exception_type']] ??= $resolution;
        }
        foreach ($exceptions as &$exception) {
            $resolution = $resolutions[$exception['staff_member_id'].'|'.$exception['type']] ?? null;
            $exception['resolution'] = $resolution ? [
                'action' => $resolution['resolution_action'],
                'reason' => $resolution['reason'],
                'resolved_by_name' => $resolution['resolved_by_name'] ?? 'Unknown',
                'resolved_at' => $resolution['resolved_at'],
            ] : null;
        }
        unset($exception);

        $normalizedFilters = $this->normalizeFilters($filters);
        $filtered = array_values(array_filter($exceptions, fn (array $exception) => ($normalizedFilters['severity'] === null || $exception['severity'] === $normalizedFilters['severity'])
            && ($normalizedFilters['type'] === null || strtolower($exception['type']) === $normalizedFilters['type'])
        ));
        $criticalCount = count(array_filter($exceptions, fn (array $exception) => $exception['severity'] === 'critical'));
        $warningCount = count($exceptions) - $criticalCount;
        $unresolvedCriticalCount = count(array_filter($exceptions, fn (array $exception) => $exception['severity'] === 'critical' && $exception['resolution'] === null));
        $types = array_values(array_unique(array_column($exceptions, 'type')));
        sort($types);
        $criticalEmployeeIds = array_values(array_unique(array_filter($criticalEmployeeIds)));
        sort($criticalEmployeeIds);
        $warningEmployeeIds = array_values(array_unique(array_filter($warningEmployeeIds)));
        sort($warningEmployeeIds);

        return [
            'payroll_id' => (int) $payroll['id'],
            'salary_month' => $payroll['salary_month'],
            'status' => $payroll['status'],
            'summary' => [
                'total_employees' => count($payroll['details']),
                'total_exception_count' => count($exceptions),
                'filtered_exception_count' => count($filtered),
                'critical_count' => $criticalCount,
                'unresolved_critical_count' => $unresolvedCriticalCount,
                'warning_count' => $warningCount,
                'filtered_critical_count' => count(array_filter($filtered, fn (array $e) => $e['severity'] === 'critical')),
                'filtered_warning_count' => count(array_filter($filtered, fn (array $e) => $e['severity'] === 'warning')),
                'critical_employee_count' => count($criticalEmployeeIds),
                'warning_employee_count' => count($warningEmployeeIds),
                'critical_staff_member_ids' => $criticalEmployeeIds,
                'warning_staff_member_ids' => $warningEmployeeIds,
            ],
            'available_types' => $types,
            'applied_filters' => $normalizedFilters,
            'exceptions' => $filtered,
        ];
    }

    private function exception(int $id, string $name, ?string $code, string $severity, string $type, string $message, array $metadata): array
    {
        return ['staff_member_id' => $id, 'employee_name' => $name, 'employee_code' => $code, 'severity' => $severity, 'type' => $type, 'message' => $message, 'metadata' => $metadata];
    }

    private function normalizeFilters(array $filters): array
    {
        $severity = $filters['severity'] ?? null;
        if (! is_string($severity) || ! in_array($severity, ['critical', 'warning'], true)) {
            $severity = null;
        }
        $type = $filters['type'] ?? null;
        $type = is_string($type) && trim($type) !== '' ? strtolower(trim($type)) : null;

        return ['severity' => $severity, 'type' => $type];
    }
}
