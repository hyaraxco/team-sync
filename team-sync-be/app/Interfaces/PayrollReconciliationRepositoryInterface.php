<?php

namespace App\Interfaces;

interface PayrollReconciliationRepositoryInterface
{
    public function getPayrollData(string $payrollId): array;

    public function hasResolution(int $payrollId, int $staffMemberId, string $exceptionType): bool;

    public function createResolution(int $payrollId, array $data, ?int $actorId): array;

    public function getResolutions(string $payrollId): array;
}
