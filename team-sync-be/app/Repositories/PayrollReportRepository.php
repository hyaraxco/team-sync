<?php

namespace App\Repositories;

use App\Interfaces\PayrollReportRepositoryInterface;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PayrollReportRepository implements PayrollReportRepositoryInterface
{
    public function getPayrollReportDetails(array $filters): Collection
    {
        return PayrollDetail::query()
            ->with(['payroll', 'staffMember.user', 'staffMember.jobInformation.team'])
            ->whereHas('payroll', function ($query) use ($filters) {
                $this->filterPayrollPeriod($query, $filters);
            })
            ->orderByDesc(Payroll::select('salary_month')
                ->whereColumn('payrolls.id', 'payroll_details.payroll_id')
                ->limit(1))
            ->orderByDesc('final_salary')
            ->get();
    }

    public function getPayrollReportBatches(array $filters): Collection
    {
        $query = Payroll::query()
            ->withCount('payrollDetails')
            ->withSum('payrollDetails as total_amount', 'final_salary')
            ->orderBy('salary_month', 'desc');
        $this->filterPayrollPeriod($query, $filters);

        return $query->get();
    }

    private function filterPayrollPeriod($query, array $filters): void
    {
        $status = $filters['status'] ?? 'all';
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if (($filters['period_type'] ?? 'monthly') === 'monthly') {
            $month = Carbon::parse($filters['month'].'-01');
            $query->whereDate('salary_month', $month->toDateString());
        } else {
            $query->whereYear('salary_month', (int) $filters['year']);
        }
    }
}
