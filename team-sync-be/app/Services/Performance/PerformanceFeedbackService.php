<?php

namespace App\Services\Performance;

use App\Interfaces\PerformanceFeedbackRepositoryInterface;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class PerformanceFeedbackService
{
    public function __construct(
        private readonly PerformanceFeedbackRepositoryInterface $repository
    ) {}

    public function getReceivedFeedback(string $employeeId, array $filters = [])
    {
        return $this->repository->getFeedbackForEmployee($employeeId, $filters);
    }

    public function getGivenFeedback(string $employeeId, array $filters = [])
    {
        return $this->repository->getFeedbackGivenByUser($employeeId, $filters);
    }

    public function getFeedbackById(int $id)
    {
        return $this->repository->getFeedbackById($id);
    }

    public function createFeedback(array $data)
    {
        return $this->repository->createFeedback($data);
    }

    public function acknowledgeFeedback(int $id)
    {
        return $this->repository->acknowledgeFeedback($id);
    }

    public function getAllowedRecipients(User $user): Collection
    {
        return $this->repository->getRecipientsForUser($user);
    }

    public function canGiveFeedbackTo(User $user, int $staffMemberId): bool
    {
        if (! $user->can('feedback-give')) {
            return false;
        }

        if ($user->can('staff-member-list') || $user->hasAnyRole(['hr', 'superadmin'])) {
            return true;
        }

        return $this->repository->isInManagedTeams($user, $staffMemberId);
    }
}
