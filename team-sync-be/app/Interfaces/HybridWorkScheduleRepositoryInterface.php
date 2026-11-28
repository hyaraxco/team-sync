<?php

namespace App\Interfaces;

use App\DTOs\HybridScheduleOverrideDecisionDto;
use App\DTOs\HybridScheduleOverrideDto;
use App\Models\HybridScheduleOverride;

interface HybridWorkScheduleRepositoryInterface
{
    public function getSchedulesPaginated(
        int $perPage,
        ?string $search = null
    );

    public function getScheduleByStaffMemberId(int $staffMemberId);

    public function getOverridesByStaffMemberIdPaginated(int $staffMemberId, int $perPage);

    public function getOverridesPaginated(
        int $perPage,
        ?string $search = null,
        ?string $status = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    );

    public function canManageOverride(HybridScheduleOverride $override): bool;

    public function createOverride(HybridScheduleOverrideDto $data, int $staffMemberId): HybridScheduleOverride;

    public function updateOverride(HybridScheduleOverride $override, HybridScheduleOverrideDecisionDto $data): HybridScheduleOverride;
}
