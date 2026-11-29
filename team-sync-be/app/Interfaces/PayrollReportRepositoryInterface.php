<?php

namespace App\Interfaces;

use Illuminate\Support\Collection;

interface PayrollReportRepositoryInterface
{
    public function getPayrollReportDetails(array $filters): Collection;

    public function getPayrollReportBatches(array $filters): Collection;
}
