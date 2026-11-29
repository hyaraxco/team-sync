<?php

namespace App\Repositories;

use App\Interfaces\PayrollReconciliationRepositoryInterface;
use App\Models\Payroll;
use App\Models\PayrollReconciliationResolution;
use App\Services\PayrollActivityLogger;
use Carbon\Carbon;

class PayrollReconciliationRepository implements PayrollReconciliationRepositoryInterface
{
    public function __construct(private readonly PayrollActivityLogger $activityLogger) {}

    public function getPayrollData(string $payrollId): array
    {
        $payroll = Payroll::query()->with([
            'payrollDetails.staffMember.user',
            'payrollDetails.staffMember.bankInformation',
        ])->findOrFail($payrollId);
        $resolutions = PayrollReconciliationResolution::query()
            ->where('payroll_id', $payroll->id)
            ->with('resolvedByUser')
            ->get();

        return [
            'id' => $payroll->id,
            'salary_month' => $payroll->salary_month ? Carbon::parse($payroll->salary_month)->toDateString() : null,
            'status' => $payroll->status->value ?? $payroll->status,
            'details' => $payroll->payrollDetails->map(function ($detail) {
                $employee = $detail->staffMember;
                $bank = $employee?->bankInformation;

                return [
                    'staff_member_id' => $detail->staff_member_id,
                    'employee_name' => $employee?->user?->name ?? 'Unknown employee',
                    'employee_code' => $employee?->code,
                    'bank_name' => $bank?->bank_name,
                    'account_number' => $bank?->account_number,
                    'account_holder_name' => $bank?->account_holder_name,
                    'final_salary' => $detail->final_salary,
                    'original_salary' => $detail->original_salary,
                    'deduction_amount' => $detail->deduction_amount,
                    'warning_flags' => $detail->warning_flags,
                ];
            })->all(),
            'resolutions' => $resolutions->map(fn (PayrollReconciliationResolution $resolution) => [
                'staff_member_id' => $resolution->staff_member_id,
                'exception_type' => $resolution->exception_type,
                'resolution_action' => $resolution->resolution_action,
                'reason' => $resolution->reason,
                'resolved_by_name' => $resolution->resolvedByUser?->name ?? 'Unknown',
                'resolved_at' => $resolution->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function hasResolution(int $payrollId, int $staffMemberId, string $exceptionType): bool
    {
        return PayrollReconciliationResolution::query()
            ->where('payroll_id', $payrollId)
            ->where('staff_member_id', $staffMemberId)
            ->where('exception_type', $exceptionType)
            ->exists();
    }

    public function createResolution(int $payrollId, array $data, ?int $actorId): array
    {
        $resolution = PayrollReconciliationResolution::create([
            'payroll_id' => $payrollId,
            'staff_member_id' => $data['staff_member_id'],
            'exception_type' => $data['exception_type'],
            'resolution_action' => $data['resolution_action'],
            'reason' => $data['reason'],
            'resolved_by' => $actorId,
            'metadata' => $data['metadata'] ?? null,
        ])->load('resolvedByUser');

        $this->activityLogger->log(
            $payrollId,
            'reconciliation_exception_resolved',
            'Reconciliation exception resolved',
            sprintf('Exception "%s" for staff member #%d was resolved with action "%s".', $data['exception_type'], $data['staff_member_id'], $data['resolution_action']),
            $actorId,
            [
                'staff_member_id' => $data['staff_member_id'],
                'exception_type' => $data['exception_type'],
                'resolution_action' => $data['resolution_action'],
            ]
        );

        return [
            'id' => $resolution->id,
            'payroll_id' => $resolution->payroll_id,
            'staff_member_id' => $resolution->staff_member_id,
            'exception_type' => $resolution->exception_type,
            'resolution_action' => $resolution->resolution_action,
            'reason' => $resolution->reason,
            'resolved_by_name' => $resolution->resolvedByUser?->name,
            'resolved_at' => $resolution->created_at?->toIso8601String(),
        ];
    }

    public function getResolutions(string $payrollId): array
    {
        $payroll = Payroll::findOrFail($payrollId);

        return PayrollReconciliationResolution::query()
            ->where('payroll_id', $payroll->id)
            ->with(['resolvedByUser', 'staffMember.user'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (PayrollReconciliationResolution $resolution) => [
                'id' => $resolution->id,
                'payroll_id' => $resolution->payroll_id,
                'staff_member_id' => $resolution->staff_member_id,
                'employee_name' => $resolution->staffMember?->user?->name ?? 'Unknown',
                'exception_type' => $resolution->exception_type,
                'resolution_action' => $resolution->resolution_action,
                'reason' => $resolution->reason,
                'resolved_by_name' => $resolution->resolvedByUser?->name ?? 'Unknown',
                'resolved_at' => $resolution->created_at?->toIso8601String(),
            ])->all();
    }
}
