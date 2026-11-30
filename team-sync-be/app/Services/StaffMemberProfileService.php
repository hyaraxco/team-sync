<?php

namespace App\Services;

use App\Interfaces\StaffMemberProfileRepositoryInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

class StaffMemberProfileService
{
    public function __construct(
        private readonly StaffMemberProfileRepositoryInterface $staffMemberProfileRepository,
    ) {}

    public function getPerformanceStatistics(string $employeeId): array
    {
        $user = Auth::user();
        $isOwnProfile = (string) $user->staffMemberProfile?->id === $employeeId;

        if (! $isOwnProfile && ! $user->hasAnyRole(['hr', 'superadmin'])) {
            if (! $user->hasRole('manager')) {
                throw new AuthorizationException('You can only view your own performance statistics.');
            }

            if (! $this->staffMemberProfileRepository->isInTeamLedBy($employeeId, $user->id)) {
                throw new AuthorizationException('You can only view performance statistics for yourself or employees in teams you lead.');
            }
        }

        return $this->staffMemberProfileRepository->getPerformanceStatistics($employeeId);
    }
}
