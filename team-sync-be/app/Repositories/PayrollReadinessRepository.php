<?php

namespace App\Repositories;

use App\Interfaces\PayrollReadinessRepositoryInterface;
use App\Models\Attendance;
use App\Models\AttendancePolicyMismatch;
use App\Models\HolidayCalendar;
use App\Models\LeaveEntitlement;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\StaffMemberProfile;
use App\Support\AttendanceHelper;
use Carbon\Carbon;
use Illuminate\Support\Collection as SupportCollection;

class PayrollReadinessRepository implements PayrollReadinessRepositoryInterface
{
    private const UNRESOLVED_MISMATCH_STATUSES = AttendancePolicyMismatch::UNRESOLVED_STATUSES;

    public function findExistingPayrollForMonth(Carbon $month, ?int $companyId): ?Payroll
    {
        return Payroll::query()
            ->whereDate('salary_month', $month->toDateString())
            ->where(fn ($query) => $companyId === null
                ? $query->whereNull('company_id')
                : $query->where('company_id', $companyId))
            ->first();
    }

    public function activeEmployeeIds(): array
    {
        return StaffMemberProfile::query()
            ->whereHas('jobInformation', fn ($query) => $query->where('status', 'active'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function employeeIdsWithAttendance(Carbon $month): array
    {
        return Attendance::query()
            ->whereDate('date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->distinct()
            ->pluck('staff_member_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function loadActiveEmployees(array $activeEmployeeIds): SupportCollection
    {
        return StaffMemberProfile::query()
            ->with([
                'user',
                'jobInformation.team',
                'jobInformation.attendancePolicy',
            ])
            ->whereIn('id', $activeEmployeeIds)
            ->whereHas('jobInformation', fn ($query) => $query->where('status', 'active'))
            ->get();
    }

    public function getAttendanceDateLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): SupportCollection
    {
        return Attendance::query()
            ->select(['staff_member_id', 'date'])
            ->whereIn('staff_member_id', $employeeIds)
            ->whereDate('date', '>=', $startDate->toDateString())
            ->whereDate('date', '<=', $endDate->toDateString())
            ->get()
            ->groupBy('staff_member_id')
            ->map(function (SupportCollection $records) {
                $lookup = [];
                foreach ($records as $record) {
                    $lookup[Carbon::parse((string) $record->date)->toDateString()] = true;
                }

                return $lookup;
            });
    }

    public function getPendingLeaveLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): array
    {
        $pending = LeaveRequest::query()
            ->whereIn('staff_member_id', $employeeIds)
            ->where('status', 'pending')
            ->whereDate('start_date', '<=', $endDate->toDateString())
            ->whereDate('end_date', '>=', $startDate->toDateString())
            ->distinct()
            ->pluck('staff_member_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return array_fill_keys($pending, true);
    }

    public function getSickProofLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): array
    {
        $unresolved = LeaveRequest::query()
            ->whereIn('staff_member_id', $employeeIds)
            ->where('status', 'approved')
            ->where('leave_type', 'sick_leave')
            ->whereDate('start_date', '<=', $endDate->toDateString())
            ->whereDate('end_date', '>=', $startDate->toDateString())
            ->where(function ($query) {
                $query->whereNull('proof_review_status')
                    ->orWhere('proof_review_status', '!=', 'approved')
                    ->orWhereNull('proof_file_path')
                    ->orWhereNull('proof_file_name')
                    ->orWhereNull('proof_mime_type')
                    ->orWhereNull('proof_size_kb')
                    ->orWhereNull('proof_uploaded_at');
            })
            ->distinct()
            ->pluck('staff_member_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return array_fill_keys($unresolved, true);
    }

    public function getMismatchLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): array
    {
        $mismatches = AttendancePolicyMismatch::query()
            ->whereIn('staff_member_id', $employeeIds)
            ->whereDate('mismatch_date', '>=', $startDate->toDateString())
            ->whereDate('mismatch_date', '<=', $endDate->toDateString())
            ->whereIn('status', self::UNRESOLVED_MISMATCH_STATUSES)
            ->distinct()
            ->pluck('staff_member_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return array_fill_keys($mismatches, true);
    }

    public function getApprovedLeavesLookup(array $employeeIds, Carbon $startDate, Carbon $endDate): SupportCollection
    {
        return LeaveRequest::query()
            ->whereIn('staff_member_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $endDate->toDateString())
            ->whereDate('end_date', '>=', $startDate->toDateString())
            ->get()
            ->groupBy('staff_member_id');
    }

    public function getEntitlementsLookup(SupportCollection $employees): SupportCollection
    {
        $employmentTypes = $employees
            ->map(fn (StaffMemberProfile $employee) => AttendanceHelper::normalizeEmploymentType((string) ($employee->jobInformation?->employment_type ?? 'full_time')))
            ->unique()
            ->values()
            ->all();

        return LeaveEntitlement::query()
            ->whereIn('employment_type', $employmentTypes)
            ->get()
            ->groupBy('employment_type')
            ->map(fn (SupportCollection $rows) => $rows->keyBy('leave_type'));
    }

    public function getHolidayCalendarsLookup(Carbon $startDate, Carbon $endDate): SupportCollection
    {
        return HolidayCalendar::query()
            ->whereDate('date', '>=', $startDate->toDateString())
            ->whereDate('date', '<=', $endDate->toDateString())
            ->get();
    }
}
