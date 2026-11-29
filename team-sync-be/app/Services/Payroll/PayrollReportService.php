<?php

namespace App\Services\Payroll;

use App\Interfaces\PayrollReportRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Support\Collection as SupportCollection;

class PayrollReportService
{
    public function __construct(private readonly PayrollReportRepositoryInterface $reportRepository) {}

    public function getPayrollReportRows(array $filters): SupportCollection
    {
        $reportType = $filters['report_type'] ?? 'summary';

        if ($reportType === 'detail') {
            return $this->reportRepository->getPayrollReportDetails($filters)
                ->map(function ($detail) {
                    $payroll = $detail->payroll;
                    $employee = $detail->staffMember;
                    $jobInformation = $employee?->jobInformation;

                    return [
                        'payroll_id' => $payroll?->id,
                        'period' => $payroll ? Carbon::parse($payroll->salary_month)->format('F Y') : '-',
                        'status' => $payroll ? ucfirst($payroll->status->value) : '-',
                        'employee_name' => $employee?->user?->name ?? 'N/A',
                        'employee_code' => $employee?->code ?? 'N/A',
                        'team_name' => $jobInformation?->team?->name ?? 'N/A',
                        'job_title' => $jobInformation?->job_title ?? 'N/A',
                        'original_salary' => (float) ($detail->original_salary ?? 0),
                        'deduction_amount' => (float) (($detail->original_salary ?? 0) - ($detail->final_salary ?? 0)),
                        'final_salary' => (float) ($detail->final_salary ?? 0),
                        'attended_days' => (int) ($detail->attended_days ?? 0),
                        'sick_days' => (int) ($detail->sick_days ?? 0),
                        'absent_days' => (int) ($detail->absent_days ?? 0),
                        'payment_date' => $payroll?->payment_date
                            ? Carbon::parse($payroll->payment_date)->format('Y-m-d')
                            : '-',
                    ];
                })->values();
        }

        return $this->reportRepository->getPayrollReportBatches($filters)
            ->map(function ($payroll) {
                return [
                    'payroll_id' => $payroll->id,
                    'period' => Carbon::parse($payroll->salary_month)->format('F Y'),
                    'status' => ucfirst($payroll->status->value),
                    'total_employee' => $payroll->payroll_details_count ?? 0,
                    'total_amount' => (float) ($payroll->total_amount ?? 0),
                    'payment_date' => $payroll->payment_date
                        ? Carbon::parse($payroll->payment_date)->format('Y-m-d')
                        : '-',
                    'created_at' => $payroll->created_at
                        ? Carbon::parse($payroll->created_at)->format('Y-m-d H:i:s')
                        : '-',
                ];
            })->values();
    }
}
