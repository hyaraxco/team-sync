<?php

namespace App\Interfaces;

use App\Models\Payroll;
use Carbon\Carbon;
use Illuminate\Support\Collection as SupportCollection;

interface PayrollReadinessRepositoryInterface
{
    public function findExistingPayrollForMonth(Carbon $month, ?int $companyId): ?Payroll;

    public function activeEmployeeIds(): array;

    public function employeeIdsWithAttendance(Carbon $month): array;

    public function loadActiveEmployees(array $activeEmployeeIds): SupportCollection;

    public function getAttendanceDateLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): SupportCollection;

    public function getPendingLeaveLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): array;

    public function getSickProofLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): array;

    public function getMismatchLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): array;

    public function getApprovedLeavesLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): SupportCollection;

    public function getEntitlementsLookup(SupportCollection $employees): SupportCollection;

    public function getHolidayCalendarsLookup(Carbon $startDate, Carbon $endDate): SupportCollection;
}
