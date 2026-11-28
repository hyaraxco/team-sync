<?php

namespace App\Services\Performance;

use App\Interfaces\PerformanceGoalRepositoryInterface;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class PerformanceGoalService
{
    public function __construct(
        private readonly PerformanceGoalRepositoryInterface $repository
    ) {}

    public function getMyGoals(string $employeeId, array $filters = [])
    {
        return $this->repository->getGoalsForEmployee($employeeId, $filters);
    }

    public function getTeamGoals(User $user, array $filters = [])
    {
        return $this->repository->getGoalsForTeam($user, $filters);
    }

    public function getGoalById(int $id)
    {
        return $this->repository->getGoalById($id);
    }

    public function createGoal(array $data)
    {
        return $this->repository->createGoal($data);
    }

    public function updateGoal(int $id, array $data)
    {
        return $this->repository->updateGoal($id, $data);
    }

    public function deleteGoal(int $id): bool
    {
        return $this->repository->deleteGoal($id);
    }

    public function addProgressUpdate(int $goalId, array $data)
    {
        return $this->repository->addProgressUpdate($goalId, $data);
    }

    public function getProgressUpdates(int $goalId)
    {
        return $this->repository->getProgressUpdates($goalId);
    }

    public function getAssignableMembers(User $user): Collection
    {
        return $this->repository->getAssignableMembers($user);
    }

    public function getLinkableGoals(User $user, int $staffMemberId): Collection
    {
        return $this->repository->getLinkableGoalsForRecipient($user, $staffMemberId);
    }
}
