<?php

namespace App\Interfaces;

use App\Models\OvertimeRecord;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface OvertimeRepositoryInterface
{
    public function getAllPaginated(
        ?string $status,
        ?int $staffMemberId,
        ?string $overtimeType,
        ?string $dateFrom,
        ?string $dateTo,
        int $perPage = 15,
        ?string $search = null
    ): LengthAwarePaginator;

    public function getById(int $id): OvertimeRecord;

    public function getByStaffMember(int $staffMemberId, ?string $status, int $perPage = 15): LengthAwarePaginator;

    public function create(array $data): OvertimeRecord;

    public function approve(OvertimeRecord $record, int $approvedBy): OvertimeRecord;

    public function reject(OvertimeRecord $record, string $reason): OvertimeRecord;

    public function getSummary(): array;

    /**
     * Sum pending and approved overtime hours for the given week.
     * Lock the matching rows to prevent race conditions when checking weekly limits.
     */
    public function getWeeklyHoursForStaffMemberLocked(int $staffMemberId, string $date): float;
}
