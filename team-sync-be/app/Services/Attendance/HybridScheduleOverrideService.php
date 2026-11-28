<?php

namespace App\Services\Attendance;

use App\DTOs\HybridScheduleOverrideDecisionDto;
use App\DTOs\HybridScheduleOverrideDto;
use App\DTOs\HybridScheduleOverrideFilterDto;
use App\Interfaces\HybridWorkScheduleRepositoryInterface;
use App\Models\HybridScheduleOverride;
use App\Models\StaffMemberProfile;
use Illuminate\Auth\Access\AuthorizationException;

class HybridScheduleOverrideService
{
    public function __construct(private readonly HybridWorkScheduleRepositoryInterface $repository) {}

    public function list(HybridScheduleOverrideFilterDto $filters)
    {
        return $this->repository->getOverridesPaginated(
            $filters->perPage,
            $filters->search,
            $filters->status,
            $filters->dateFrom,
            $filters->dateTo,
        );
    }

    public function create(StaffMemberProfile $profile, HybridScheduleOverrideDto $data): HybridScheduleOverride
    {
        return $this->repository->createOverride($data, $profile->id);
    }

    public function approve(HybridScheduleOverride $override, ?StaffMemberProfile $approver): HybridScheduleOverride
    {
        $this->assertManageable($override);
        $this->assertPending($override, 'Hanya permintaan dengan status pending yang dapat disetujui.');

        return $this->repository->updateOverride($override, new HybridScheduleOverrideDecisionDto($approver?->id, approved: true));
    }

    public function reject(HybridScheduleOverride $override, string $reviewNotes): HybridScheduleOverride
    {
        $this->assertManageable($override);
        $this->assertPending($override, 'Hanya permintaan dengan status pending yang dapat ditolak.');

        return $this->repository->updateOverride($override, new HybridScheduleOverrideDecisionDto(reviewNotes: $reviewNotes));
    }

    private function assertManageable(HybridScheduleOverride $override): void
    {
        if (! $this->repository->canManageOverride($override)) {
            throw new AuthorizationException('Forbidden.');
        }
    }

    private function assertPending(HybridScheduleOverride $override, string $message): void
    {
        if ($override->status !== 'pending') {
            throw new HybridScheduleOverrideStateException($message);
        }
    }
}
