<?php

namespace App\Interfaces;

use Illuminate\Support\Collection;

interface PayrollAnalyticsRepositoryInterface
{
    public function getComparisonPayroll(string $month): mixed;

    public function getComparisonTotals(string $payrollId): mixed;

    public function getAnalyticsPeriods(int $months): Collection;

    public function getBpjsPeriods(int $months): Collection;

    public function getDeductionTotals(string $fromDate): mixed;

    public function getStatisticsData(): array;

    public function getPayrollStatisticsData(string $payrollId): array;

    public function getSettingVersionWithPrevious(int $versionId): array;
}
