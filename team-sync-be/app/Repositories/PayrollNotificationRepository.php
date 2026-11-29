<?php

namespace App\Repositories;

use App\Enums\PayrollStatus;
use App\Interfaces\PayrollNotificationRepositoryInterface;
use App\Models\Payroll;
use App\Models\PayrollNotificationDelivery;
use App\Services\EmailService;
use App\Services\PayrollActivityLogger;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

class PayrollNotificationRepository implements PayrollNotificationRepositoryInterface
{
    public function __construct(
        private readonly EmailService $emailService,
        private readonly PayrollActivityLogger $activityLogger,
    ) {}

    public function resendNotifications(string $payrollId, ?int $actorId): Payroll
    {
        return DB::transaction(function () use ($payrollId, $actorId) {
            $payroll = Payroll::withCount('payrollDetails')->findOrFail($payrollId);

            if ($payroll->status !== PayrollStatus::PAID) {
                throw new \Exception('Notifications can only be resent for paid payrolls');
            }

            $this->activityLogger->log(
                $payroll->id,
                'notifications_resent',
                'Payroll notifications resent',
                'Payroll payment notifications were resent manually to employees.',
                $actorId,
                [
                    'payroll_detail_count' => $payroll->payroll_details_count ?? 0,
                ]
            );

            DB::afterCommit(function () use ($payroll) {
                $this->emailService->sendPayrollPaidNotifications(
                    $payroll->id,
                    PayrollNotificationDelivery::TRIGGER_MANUAL_RESEND
                );
            });

            return $payroll;
        });
    }

    public function getDeliverySummary(string $payrollId): array
    {
        $payroll = Payroll::query()
            ->withCount('payrollDetails')
            ->findOrFail($payrollId);

        $deliveries = PayrollNotificationDelivery::query()
            ->with(['staffMember.user'])
            ->where('payroll_id', $payrollId)
            ->orderByDesc('id')
            ->get();

        $totalRecipients = (int) ($payroll->payroll_details_count ?? 0);
        $sentCount = $deliveries->where('delivery_status', PayrollNotificationDelivery::STATUS_SENT)->count();
        $failedCount = $deliveries->where('delivery_status', PayrollNotificationDelivery::STATUS_FAILED)->count();
        $skippedCount = $deliveries->where('delivery_status', PayrollNotificationDelivery::STATUS_SKIPPED)->count();
        $deliveryRate = $totalRecipients > 0
            ? round(($sentCount / $totalRecipients) * 100, 1)
            : 0;

        $summary = [
            'total_recipients' => $totalRecipients,
            'total_attempts' => $deliveries->count(),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'skipped_count' => $skippedCount,
            'delivery_rate' => $deliveryRate,
            'auto_attempt_count' => $deliveries->where('trigger_type', PayrollNotificationDelivery::TRIGGER_AUTO_PAID)->count(),
            'manual_attempt_count' => $deliveries->where('trigger_type', PayrollNotificationDelivery::TRIGGER_MANUAL_RESEND)->count(),
            'last_attempt_at' => optional($deliveries->first()?->created_at)->toIso8601String(),
            'last_sent_at' => optional(
                $deliveries->firstWhere('delivery_status', PayrollNotificationDelivery::STATUS_SENT)?->sent_at
            )->toIso8601String(),
        ];

        $attemptCountByDetail = $deliveries
            ->filter(fn (PayrollNotificationDelivery $delivery) => $delivery->payroll_detail_id !== null)
            ->groupBy('payroll_detail_id')
            ->map(fn (SupportCollection $items) => $items->count());

        $latestByEmployee = $deliveries
            ->filter(fn (PayrollNotificationDelivery $delivery) => $delivery->payroll_detail_id !== null)
            ->unique('payroll_detail_id')
            ->values()
            ->map(function (PayrollNotificationDelivery $delivery) use ($attemptCountByDetail) {
                $attemptCount = (int) ($attemptCountByDetail->get($delivery->payroll_detail_id) ?? 0);
                $payslipPath = $delivery->payroll_detail_id
                    ? '/admin/my-payroll/'.(int) $delivery->payroll_detail_id
                    : null;

                return [
                    'payroll_detail_id' => (int) $delivery->payroll_detail_id,
                    'staff_member_id' => $delivery->staff_member_id ? (int) $delivery->staff_member_id : null,
                    'employee_name' => $delivery->staffMember?->user?->name,
                    'employee_code' => $delivery->staffMember?->code,
                    'recipient_email' => $delivery->recipient_email,
                    'delivery_status' => $delivery->delivery_status,
                    'trigger_type' => $delivery->trigger_type,
                    'failure_reason' => $delivery->failure_reason,
                    'sent_at' => optional($delivery->sent_at)->toIso8601String(),
                    'attempted_at' => optional($delivery->created_at)->toIso8601String(),
                    'attempt_count' => $attemptCount,
                    'payslip_path' => $payslipPath,
                ];
            })
            ->values()
            ->all();

        return [
            'summary' => $summary,
            'latest_by_employee' => $latestByEmployee,
        ];
    }
}
