<?php

namespace App\Repositories;

use App\Interfaces\PerformanceFeedbackRepositoryInterface;
use App\Models\PerformanceFeedback;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class PerformanceFeedbackRepository implements PerformanceFeedbackRepositoryInterface
{
    public function getFeedbackForEmployee(string $employeeId, array $filters = []): LengthAwarePaginator
    {
        $query = PerformanceFeedback::with(['giver', 'linkedGoal'])
            ->where('staff_member_id', $employeeId);

        // Add logic here to filter out private feedback if the user is not the employee, their manager, or HR
        if (isset($filters['exclude_private']) && $filters['exclude_private']) {
            $query->where('is_private', false);
        }

        if (isset($filters['feedback_type'])) {
            $query->where('feedback_type', $filters['feedback_type']);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function getFeedbackGivenByUser(string $userId, array $filters = []): LengthAwarePaginator
    {
        $query = PerformanceFeedback::with(['staffMember', 'linkedGoal'])
            ->where('given_by', $userId);

        if (isset($filters['feedback_type'])) {
            $query->where('feedback_type', $filters['feedback_type']);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function getFeedbackById(int $id)
    {
        return PerformanceFeedback::with(['staffMember', 'giver', 'linkedGoal'])->findOrFail($id);
    }

    public function createFeedback(array $data)
    {
        return PerformanceFeedback::create($data);
    }

    public function acknowledgeFeedback(int $id)
    {
        $feedback = $this->getFeedbackById($id);
        $feedback->update(['acknowledged_at' => now()]);

        return $feedback;
    }

    public function getRecipientsForUser(User $user): Collection
    {
        $query = StaffMemberProfile::with(['user', 'jobInformation']);

        if ($user->staffMemberProfile?->id) {
            $query->where('id', '!=', $user->staffMemberProfile->id);
        }

        if (! $user->can('staff-member-list') && ! $user->hasAnyRole(['hr', 'superadmin'])) {
            $teamIds = $user->leadTeams()->select('teams.id');

            $query->where(function ($subQuery) use ($teamIds) {
                $subQuery->whereHas('teamMembers', fn ($members) => $members
                    ->whereNull('left_at')
                    ->whereIn('team_id', $teamIds))
                    ->orWhereHas('jobInformation', fn ($job) => $job->whereIn('team_id', $teamIds));
            });
        }

        return $query->orderBy('id')->get();
    }

    public function isInManagedTeams(User $user, int $staffMemberId): bool
    {
        if ($staffMemberId <= 0) {
            return false;
        }

        if ($user->staffMemberProfile?->id === $staffMemberId) {
            return false;
        }

        $teamIds = $user->leadTeams()->select('teams.id');

        return StaffMemberProfile::whereKey($staffMemberId)
            ->where(function ($query) use ($teamIds) {
                $query->whereHas('teamMembers', fn ($members) => $members
                    ->whereNull('left_at')
                    ->whereIn('team_id', $teamIds))
                    ->orWhereHas('jobInformation', fn ($job) => $job->whereIn('team_id', $teamIds));
            })
            ->exists();
    }
}
