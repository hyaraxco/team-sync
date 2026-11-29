<?php

namespace App\Services\Payroll;

use App\Interfaces\PayrollRepositoryInterface;
use App\Models\Payroll;

class PayrollGenerationService
{
    public function __construct(
        private readonly PayrollRepositoryInterface $payrollRepository,
        private readonly PayrollReadinessService $readinessService,
    ) {}

    public function generatePayroll(string $salaryMonth, ?int $actorId = null, ?int $companyId = null): Payroll
    {
        return $this->payrollRepository->generatePayroll($salaryMonth, $actorId, $companyId);
    }

    public function getGenerateReadiness(string $salaryMonth): array
    {
        return $this->readinessService->getGenerateReadiness($salaryMonth);
    }

    public function getReadinessDashboard(string $salaryMonth): array
    {
        return $this->readinessService->getReadinessDashboard($salaryMonth);
    }

    public function getReadinessTeamSummary(string $salaryMonth): array
    {
        return $this->readinessService->getReadinessTeamSummary($salaryMonth);
    }
}
