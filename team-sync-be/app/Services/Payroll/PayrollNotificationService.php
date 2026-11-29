<?php

namespace App\Services\Payroll;

use App\Interfaces\PayrollNotificationRepositoryInterface;
use App\Models\Payroll;

class PayrollNotificationService
{
    public function __construct(private readonly PayrollNotificationRepositoryInterface $repository) {}

    public function resendNotifications(string $payrollId, ?int $actorId = null): Payroll
    {
        return $this->repository->resendNotifications($payrollId, $actorId);
    }

    public function getNotificationDeliverySummary(string $payrollId): array
    {
        return $this->repository->getDeliverySummary($payrollId);
    }
}
