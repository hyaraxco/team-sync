<?php

namespace App\Repositories;

use App\Enums\PayrollStatus;
use App\Interfaces\PayrollAnalyticsRepositoryInterface;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Models\PayrollSettingVersion;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PayrollAnalyticsRepository implements PayrollAnalyticsRepositoryInterface
{
    public function getComparisonPayroll(string $month): mixed
    {
        return Payroll::query()
            ->whereIn('status', [PayrollStatus::APPROVED, PayrollStatus::PAID])
            ->whereDate('salary_month', Carbon::parse($month)->startOfMonth()->toDateString())
            ->first();
    }

    public function getComparisonTotals(string $payrollId): mixed
    {
        return PayrollDetail::query()->where('payroll_id', $payrollId)->select([
            DB::raw('COUNT(DISTINCT staff_member_id) as employee_count'),
            DB::raw('COALESCE(SUM(original_salary), 0) as gross_salary'),
            DB::raw('0 as allowances'),
            DB::raw('COALESCE(SUM(deduction_amount), 0) as total_deductions'),
            DB::raw('COALESCE(SUM(bpjs_tk_employee + bpjs_kes_employee), 0) as bpjs_deductions'),
            DB::raw('COALESCE(SUM(bpjs_tk_employer + bpjs_kes_employer), 0) as bpjs_employer'),
            DB::raw('COALESCE(SUM(pph21_amount), 0) as tax_amount'),
            DB::raw('COALESCE(SUM(final_salary), 0) as net_salary'),
        ])->first();
    }

    public function getAnalyticsPeriods(int $months): Collection
    {
        return Payroll::query()
            ->leftJoin('payroll_details', 'payroll_details.payroll_id', '=', 'payrolls.id')
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED, PayrollStatus::PAID])
            ->groupBy(DB::raw('DATE(payrolls.salary_month)'))
            ->orderByDesc(DB::raw('DATE(payrolls.salary_month)'))
            ->limit($months)
            ->get([
                DB::raw('DATE(payrolls.salary_month) as salary_month'),
                DB::raw('COUNT(DISTINCT payrolls.id) as payroll_count'),
                DB::raw('COUNT(DISTINCT payroll_details.staff_member_id) as employee_count'),
                DB::raw('COALESCE(SUM(payroll_details.final_salary), 0) as total_amount'),
                DB::raw('COALESCE(AVG(payroll_details.final_salary), 0) as average_salary'),
                DB::raw('COALESCE(SUM(payroll_details.deduction_amount), 0) as total_deductions'),
            ])->sortBy('salary_month')->values();
    }

    public function getBpjsPeriods(int $months): Collection
    {
        return Payroll::query()
            ->leftJoin('payroll_details', 'payroll_details.payroll_id', '=', 'payrolls.id')
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED, PayrollStatus::PAID])
            ->groupBy(DB::raw('DATE(payrolls.salary_month)'))
            ->orderByDesc(DB::raw('DATE(payrolls.salary_month)'))
            ->limit($months)
            ->get([
                DB::raw('DATE(payrolls.salary_month) as salary_month'),
                DB::raw('COALESCE(SUM(payroll_details.bpjs_tk_employee), 0) as bpjs_tk_employee_total'),
                DB::raw('COALESCE(SUM(payroll_details.bpjs_tk_employer), 0) as bpjs_tk_employer_total'),
                DB::raw('COALESCE(SUM(payroll_details.bpjs_kes_employee), 0) as bpjs_kes_employee_total'),
                DB::raw('COALESCE(SUM(payroll_details.bpjs_kes_employer), 0) as bpjs_kes_employer_total'),
            ])->keyBy('salary_month');
    }

    public function getDeductionTotals(string $fromDate): mixed
    {
        return Payroll::query()
            ->leftJoin('payroll_details', 'payroll_details.payroll_id', '=', 'payrolls.id')
            ->whereIn('payrolls.status', [PayrollStatus::APPROVED, PayrollStatus::PAID])
            ->whereDate('payrolls.salary_month', '>=', $fromDate)
            ->select([
                DB::raw('COALESCE(SUM(payroll_details.absent_days), 0) as total_absent_days'),
                DB::raw('COALESCE(SUM(payroll_details.half_day_count), 0) as total_half_days'),
                DB::raw('COALESCE(SUM(payroll_details.unpaid_leave_days), 0) as total_unpaid_leave_days'),
                DB::raw('COALESCE(SUM(payroll_details.deduction_amount), 0) as total_deduction_amount'),
            ])->first();
    }

    public function getStatisticsData(): array
    {
        $currentMonth = now()->startOfMonth();
        $lastMonth = now()->subMonth()->startOfMonth();
        $currentPayroll = Payroll::where('salary_month', $currentMonth->format('Y-m-d'))->first();
        $lastPayroll = Payroll::where('salary_month', $lastMonth->format('Y-m-d'))->first();
        $currentDetails = $currentPayroll?->payrollDetails();

        return [
            'total_employees' => $currentDetails?->count() ?? 0,
            'total_salary_current_month' => $currentDetails?->sum('final_salary') ?? 0,
            'total_salary_last_month' => $lastPayroll?->payrollDetails()->sum('final_salary') ?? 0,
            'total_deductions' => $currentDetails?->selectRaw('SUM(original_salary - final_salary) as total_deductions')->value('total_deductions') ?? 0,
            'paid_payrolls' => Payroll::where('status', PayrollStatus::PAID)->whereYear('salary_month', now()->year)->count(),
            'pending_payrolls' => Payroll::where('status', PayrollStatus::PENDING)->count(),
        ];
    }

    public function getPayrollStatisticsData(string $payrollId): array
    {
        $payroll = Payroll::findOrFail($payrollId);
        $stats = PayrollDetail::where('payroll_id', $payrollId)->selectRaw('
            COUNT(*) as total_employees,
            SUM(original_salary) as total_original_salary,
            SUM(final_salary) as total_final_salary,
            SUM(original_salary - final_salary) as total_deductions,
            AVG(final_salary) as average_salary,
            MAX(final_salary) as highest_salary,
            MIN(final_salary) as lowest_salary,
            SUM(attended_days) as total_attended_days,
            SUM(sick_days) as total_sick_days,
            SUM(absent_days) as total_absent_days
        ')->first();

        return ['payroll' => $payroll, 'stats' => $stats];
    }

    public function getSettingVersionWithPrevious(int $versionId): array
    {
        $version = PayrollSettingVersion::with('updatedBy')->findOrFail($versionId);

        $previousVersion = PayrollSettingVersion::query()
            ->where('payroll_setting_id', $version->payroll_setting_id)
            ->where('version_number', '<', $version->version_number)
            ->orderByDesc('version_number')
            ->first();

        return [
            'version' => $version,
            'previous' => $previousVersion,
        ];
    }
}
