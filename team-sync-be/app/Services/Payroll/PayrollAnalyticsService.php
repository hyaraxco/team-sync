<?php

namespace App\Services\Payroll;

use App\Constants\CacheConstants;
use App\Enums\PayrollStatus;
use App\Interfaces\PayrollAnalyticsRepositoryInterface;
use App\Models\PayrollSetting;
use Carbon\Carbon;

class PayrollAnalyticsService
{
    public function __construct(private readonly PayrollAnalyticsRepositoryInterface $repository) {}

    public function getStatistics(): array
    {
        $data = $this->repository->getStatisticsData();
        $employees = $data['total_employees'];
        $current = $data['total_salary_current_month'];
        $last = $data['total_salary_last_month'];

        return [
            'total_payroll' => $employees,
            'pending_review' => $data['pending_payrolls'],
            'finalized' => $data['paid_payrolls'],
            'total_amount' => round((float) $current, 2),
            'average_salary' => $employees > 0 ? round((float) $current / $employees, 2) : 0,
            'deductions' => round((float) $data['total_deductions'], 2),
            'total_employees' => $employees,
            'total_salary_current_month' => round((float) $current, 2),
            'total_salary_last_month' => round((float) $last, 2),
            'salary_change' => $last > 0 ? round((($current - $last) / $last) * 100, 1) : 0,
            'paid_payrolls' => $data['paid_payrolls'],
            'pending_payrolls' => $data['pending_payrolls'],
        ];
    }

    public function getPayrollStatistics(string $payrollId): array
    {
        $cacheKey = CacheConstants::CACHE_KEY_PAYROLL_STATISTICS.$payrollId.'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($payrollId) {
            $data = $this->repository->getPayrollStatisticsData($payrollId);
            $payroll = $data['payroll'];
            $stats = $data['stats'];

            return [
                'payroll_id' => $payroll->id,
                'salary_month' => $payroll->salary_month,
                'status' => $payroll->status,
                'payment_date' => $payroll->payment_date,
                'processed_date' => $payroll->created_at->format('Y-m-d'),
                'total_employees' => $stats->total_employees ?? 0,
                'total_amount' => round((float) ($stats->total_final_salary ?? 0), 2),
                'total_original_salary' => round((float) ($stats->total_original_salary ?? 0), 2),
                'total_deductions' => round((float) ($stats->total_deductions ?? 0), 2),
                'average_salary' => round((float) ($stats->average_salary ?? 0), 2),
                'highest_salary' => round((float) ($stats->highest_salary ?? 0), 2),
                'lowest_salary' => round((float) ($stats->lowest_salary ?? 0), 2),
                'total_attended_days' => $stats->total_attended_days ?? 0,
                'total_sick_days' => $stats->total_sick_days ?? 0,
                'total_absent_days' => $stats->total_absent_days ?? 0,
            ];
        });
    }

    public function getComparison(string $month1, string $month2): array
    {
        $cacheKey = CacheConstants::CACHE_KEY_PAYROLL_ANALYTICS.'_compare_'.$month1.'_'.$month2;

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($month1, $month2) {
            $m1 = $this->comparisonPeriod($month1, $this->repository->getComparisonPayroll($month1));
            $m2 = $this->comparisonPeriod($month2, $this->repository->getComparisonPayroll($month2));
            $metrics = ['employee_count', 'gross_salary', 'allowances', 'deductions', 'bpjs_deductions', 'bpjs_employer', 'tax_amount', 'net_salary'];
            $variances = [];

            foreach ($metrics as $metric) {
                $diff = $m2[$metric] - $m1[$metric];
                $pct = $m1[$metric] > 0 ? ($diff / $m1[$metric]) * 100 : ($m2[$metric] > 0 ? 100 : 0);
                $variances[$metric] = [
                    'difference' => $diff,
                    'percentage' => round($pct, 2),
                ];
            }

            return ['month1' => $m1, 'month2' => $m2, 'variances' => $variances];
        });
    }

    private function comparisonPeriod(string $month, mixed $payroll): array
    {
        $period = Carbon::parse($month)->format('F Y');
        if (! $payroll) {
            return [
                'period' => $period,
                'found' => false,
                'employee_count' => 0,
                'gross_salary' => 0,
                'allowances' => 0,
                'deductions' => 0,
                'bpjs_deductions' => 0,
                'bpjs_employer' => 0,
                'tax_amount' => 0,
                'net_salary' => 0,
            ];
        }

        $details = $this->repository->getComparisonTotals((string) $payroll->id);

        return [
            'period' => $period,
            'found' => true,
            'employee_count' => (int) ($details->employee_count ?? 0),
            'gross_salary' => (float) ($details->gross_salary ?? 0),
            'allowances' => (float) ($details->allowances ?? 0),
            'deductions' => (float) ($details->total_deductions ?? 0),
            'bpjs_deductions' => (float) ($details->bpjs_deductions ?? 0),
            'bpjs_employer' => (float) ($details->bpjs_employer ?? 0),
            'tax_amount' => (float) ($details->tax_amount ?? 0),
            'net_salary' => (float) ($details->net_salary ?? 0),
        ];
    }

    public function getAnalytics(int $months = 6): array
    {
        $months = max(1, min(24, $months));
        $cacheKey = CacheConstants::CACHE_KEY_PAYROLL_ANALYTICS.$months.'_'.now()->format('Y-m-d-H');

        return cache()->remember($cacheKey, CacheConstants::ONE_HOUR, function () use ($months) {
            $periods = $this->repository->getAnalyticsPeriods($months);
            $trends = $periods->map(function ($row) {
                $month = Carbon::parse($row->salary_month)->startOfMonth();
                $amount = (float) $row->total_amount;
                $deductions = (float) $row->total_deductions;

                return [
                    'salary_month' => $month->toDateString(),
                    'label' => $month->format('M Y'),
                    'payroll_count' => (int) $row->payroll_count,
                    'employee_count' => (int) $row->employee_count,
                    'total_amount' => round($amount, 2),
                    'average_salary' => round((float) $row->average_salary, 2),
                    'total_deductions' => round($deductions, 2),
                    'deduction_rate' => $amount > 0 ? round($deductions / $amount, 4) : 0,
                ];
            })->values();

            $first = $trends->first();
            $last = $trends->last();
            $amount = (float) $trends->sum('total_amount');
            $deductions = (float) $trends->sum('total_deductions');
            $totalEmployees = (int) $trends->sum('employee_count');
            $firstAmount = (float) ($first['total_amount'] ?? 0);
            $firstRate = (float) ($first['deduction_rate'] ?? 0);
            $lastRate = (float) ($last['deduction_rate'] ?? 0);

            $bpjs = $this->repository->getBpjsPeriods($months);
            $reasons = $this->repository->getDeductionTotals($first['salary_month'] ?? now()->subMonths($months)->toDateString());

            $enhanced = $trends->map(function ($t) use ($bpjs) {
                $row = $bpjs->get($t['salary_month']);
                $tk = (float) ($row->bpjs_tk_employee_total ?? 0);
                $kes = (float) ($row->bpjs_kes_employee_total ?? 0);
                $tkEr = (float) ($row->bpjs_tk_employer_total ?? 0);
                $kesEr = (float) ($row->bpjs_kes_employer_total ?? 0);
                $emp = round($tk + $kes, 2);
                $empr = round($tkEr + $kesEr, 2);

                return [
                    ...$t,
                    'bpjs_employee_total' => $emp,
                    'bpjs_employer_total' => $empr,
                    'bpjs_combined_total' => round($emp + $empr, 2),
                ];
            })->values();

            return [
                'periods_requested' => $months,
                'periods_returned' => $trends->count(),
                'status_scope' => [PayrollStatus::APPROVED->value, PayrollStatus::PAID->value],
                'reporting_period' => [
                    'start_month' => $first['salary_month'] ?? null,
                    'end_month' => $last['salary_month'] ?? null,
                    'as_of_timestamp' => now()->toIso8601String(),
                ],
                'summary' => [
                    'total_payroll_batches' => (int) $trends->sum('payroll_count'),
                    'total_employee_entries' => $totalEmployees,
                    'total_amount' => round($amount, 2),
                    'total_deductions' => round($deductions, 2),
                    'average_salary_across_periods' => $totalEmployees > 0 ? round($amount / $totalEmployees, 2) : 0,
                    'average_deduction_rate' => $amount > 0 ? round($deductions / $amount, 4) : 0,
                ],
                'growth_metrics' => [
                    'salary_growth_percentage' => $firstAmount > 0 ? round(((float) $last['total_amount'] - $firstAmount) / $firstAmount * 100, 2) : 0,
                    'headcount_change' => (int) ($last['employee_count'] ?? 0) - (int) ($first['employee_count'] ?? 0),
                    'deduction_rate_change' => round($lastRate - $firstRate, 4),
                ],
                'trends' => $enhanced->all(),
                'average_salary_trend' => $enhanced->map(fn ($t) => ['salary_month' => $t['salary_month'], 'label' => $t['label'], 'average_salary' => $t['average_salary']])->all(),
                'total_deductions_trend' => $enhanced->map(fn ($t) => ['salary_month' => $t['salary_month'], 'label' => $t['label'], 'total_deductions' => $t['total_deductions']])->all(),
                'headcount_vs_payroll_growth' => $enhanced->map(fn ($t) => ['salary_month' => $t['salary_month'], 'label' => $t['label'], 'employee_count' => $t['employee_count'], 'total_amount' => $t['total_amount']])->all(),
                'bpjs_contribution_trend' => $enhanced->map(fn ($t) => ['salary_month' => $t['salary_month'], 'label' => $t['label'], 'bpjs_employee_total' => $t['bpjs_employee_total'], 'bpjs_employer_total' => $t['bpjs_employer_total'], 'bpjs_combined_total' => $t['bpjs_combined_total']])->all(),
                'top_deduction_reasons' => $this->topDeductionReasons($reasons),
            ];
        });
    }

    public function getSettingVersionDiff(int $versionId): array
    {
        $versionData = $this->repository->getSettingVersionWithPrevious($versionId);
        $version = $versionData['version'];
        $previousVersion = $versionData['previous'];

        $trackedFields = PayrollSetting::VERSIONED_FIELDS;
        $changes = [];

        if ($previousVersion) {
            foreach ($trackedFields as $field) {
                $oldValue = $previousVersion->{$field};
                $newValue = $version->{$field};

                $normalizedOld = $this->normalizeVersionFieldValue($field, $oldValue);
                $normalizedNew = $this->normalizeVersionFieldValue($field, $newValue);

                if ($normalizedOld !== $normalizedNew) {
                    $changes[] = [
                        'field' => $field,
                        'old_value' => $oldValue,
                        'new_value' => $newValue,
                    ];
                }
            }
        }

        return [
            'version_id' => $version->id,
            'version_number' => (int) $version->version_number,
            'effective_at' => $version->effective_at?->toIso8601String(),
            'updated_by' => $version->updatedBy ? [
                'id' => $version->updatedBy->id,
                'name' => $version->updatedBy->name,
            ] : null,
            'previous_version_number' => $previousVersion ? (int) $previousVersion->version_number : null,
            'has_previous' => $previousVersion !== null,
            'changes' => $changes,
        ];
    }

    private function normalizeVersionFieldValue(string $field, mixed $value): string
    {
        if ($field === 'absent_deduction_rate') {
            return number_format((float) $value, 2, '.', '');
        }

        if ($field === 'note_template') {
            return trim((string) ($value ?? ''));
        }

        return (string) ($value ?? '');
    }

    private function topDeductionReasons(mixed $totals): array
    {
        $reasons = [
            ['reason' => 'absent', 'days' => (int) ($totals->total_absent_days ?? 0)],
            ['reason' => 'half_day', 'days' => (int) ($totals->total_half_days ?? 0)],
            ['reason' => 'unpaid_leave', 'days' => (int) ($totals->total_unpaid_leave_days ?? 0)],
        ];
        usort($reasons, fn ($a, $b) => $b['days'] <=> $a['days']);

        return $reasons;
    }
}
