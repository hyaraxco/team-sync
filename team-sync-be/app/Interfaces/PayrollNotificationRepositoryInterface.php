<?php

namespace App\Interfaces;

use App\Models\Payroll;

interface PayrollNotificationRepositoryInterface
{
    public function resendNotifications(string $payrollId, ?int $actorId): Payroll;

    public function getDeliverySummary(string $payrollId): array;
}
