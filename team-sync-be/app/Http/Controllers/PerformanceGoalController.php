<?php

namespace App\Http\Controllers;

use App\DTOs\Performance\GoalDto;
use App\Helpers\ResponseHelper;
use App\Http\Requests\Performance\CreateGoalRequest;
use App\Http\Requests\Performance\LinkableGoalRequest;
use App\Http\Requests\Performance\ProgressUpdateGoalRequest;
use App\Http\Requests\Performance\TeamGoalListRequest;
use App\Http\Requests\Performance\UpdateGoalRequest;
use App\Http\Resources\Performance\FeedbackRecipientResource;
use App\Http\Resources\Performance\LinkableGoalResource;
use App\Notifications\Performance\GoalAssigned;
use App\Notifications\Performance\GoalProgressUpdated;
use App\Services\Performance\PerformanceGoalService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Middleware\PermissionMiddleware;

class PerformanceGoalController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            // My goals / team goals / show / progress: require goal-create-own (everyone with self-service)
            new Middleware(
                PermissionMiddleware::using('goal-create-own'),
                only: ['getMyGoals', 'getProgressUpdates', 'show']
            ),
            // Team goals: only those who can assign goals to others
            new Middleware(
                PermissionMiddleware::using('goal-assign-team'),
                only: ['getTeamGoals', 'getAssignees']
            ),
            new Middleware(
                PermissionMiddleware::using(['feedback-give|goal-assign-team']),
                only: ['getLinkableGoals']
            ),
            // Create, update, delete, progress update: require goal-create-own minimum
            new Middleware(
                PermissionMiddleware::using('goal-create-own'),
                only: ['store', 'update', 'destroy', 'addProgressUpdate']
            ),
        ];
    }

    public function __construct(
        private PerformanceGoalService $goalService
    ) {}

    public function getMyGoals(Request $request)
    {
        $goals = $this->goalService->getMyGoals((string) Auth::user()->staffMemberProfile?->id, $request->only(['status', 'cycle_id']));

        return ResponseHelper::jsonResponse(true, 'My goals retrieved successfully', $goals);
    }

    public function getTeamGoals(TeamGoalListRequest $request)
    {
        $goals = $this->goalService->getTeamGoals(Auth::user(), $request->validated());

        return ResponseHelper::jsonResponse(true, 'Team goals retrieved successfully', $goals);
    }

    public function getAssignees()
    {
        $members = $this->goalService->getAssignableMembers(Auth::user());

        return ResponseHelper::jsonResponse(
            true,
            'Assignable team members retrieved successfully',
            FeedbackRecipientResource::collection($members)
        );
    }

    public function getLinkableGoals(LinkableGoalRequest $request)
    {
        $goals = $this->goalService->getLinkableGoals(
            Auth::user(),
            (int) $request->validated('staff_member_id')
        );

        return ResponseHelper::jsonResponse(
            true,
            'Linkable goals retrieved successfully',
            LinkableGoalResource::collection($goals)
        );
    }

    public function store(CreateGoalRequest $request)
    {
        $data = $request->validated();
        $data['assigned_by'] = (int) $data['staff_member_id'] === $request->user()->staffMemberProfile?->id
            ? null
            : $request->user()->staffMemberProfile?->id;
        $dto = GoalDto::fromRequest($data);
        $goal = $this->goalService->createGoal($dto->toArray());

        // Notify the assigned staff member when a manager assigns a goal to them
        $goal->load(['staffMember.user']);
        $assigner = Auth::user();
        if ($goal->staffMember?->user && $goal->staff_member_id !== $assigner->staffMemberProfile?->id) {
            $goal->staffMember->user->notify(new GoalAssigned(
                goalId: $goal->id,
                goalTitle: $goal->title,
                assignedByName: $assigner->name ?? 'Manager',
            ));
        }

        return ResponseHelper::jsonResponse(true, 'Goal created successfully', $goal, 201);
    }

    public function show(int $id)
    {
        $goal = $this->goalService->getGoalById($id);

        $user = Auth::user();
        if (! $user->can('view', $goal)) {
            return ResponseHelper::jsonResponse(false, 'Forbidden.', null, 403);
        }

        return ResponseHelper::jsonResponse(true, 'Goal retrieved successfully', $goal);
    }

    public function update(UpdateGoalRequest $request, int $id)
    {
        $goal = $this->goalService->getGoalById($id);

        $user = Auth::user();
        if (! $user->can('update', $goal)) {
            return ResponseHelper::jsonResponse(false, 'You can only update your own goals.', null, 403);
        }

        $goal = $this->goalService->updateGoal($id, $request->validated());

        return ResponseHelper::jsonResponse(true, 'Goal updated successfully', $goal);
    }

    public function destroy(int $id)
    {
        try {
            $goal = $this->goalService->getGoalById($id);

            $user = Auth::user();
            if (! $user->can('delete', $goal)) {
                return ResponseHelper::jsonResponse(false, 'You can only delete your own goals.', null, 403);
            }

            $this->goalService->deleteGoal($id);

            return ResponseHelper::jsonResponse(true, 'Goal deleted successfully');
        } catch (\Exception $e) {
            Log::warning('PerformanceGoalController::destroy: '.$e->getMessage());

            return ResponseHelper::jsonResponse(false, 'Failed to delete goal. It may be linked to a completed review.', null, 400);
        }
    }

    public function addProgressUpdate(ProgressUpdateGoalRequest $request, int $id)
    {
        $goal = $this->goalService->getGoalById($id);

        $user = Auth::user();
        if (! $user->can('update', $goal)) {
            return ResponseHelper::jsonResponse(false, 'You can only update progress on your own goals.', null, 403);
        }

        $update = $this->goalService->addProgressUpdate($id, $request->validated());

        // Notify the goal assigner/manager about progress update
        $goal->load(['assigner.user']);
        $updater = Auth::user();
        if ($goal->assigner?->user && $goal->assigner->user->id !== $updater->id) {
            $goal->assigner->user->notify(new GoalProgressUpdated(
                goalId: $goal->id,
                goalTitle: $goal->title,
                employeeName: $updater->name ?? 'Employee',
                progressPercentage: (int) ($request->validated()['completion_percentage'] ?? $goal->completion_percentage ?? 0),
            ));
        }

        return ResponseHelper::jsonResponse(true, 'Progress update added successfully', $update, 201);
    }

    public function getProgressUpdates(int $id)
    {
        $goal = $this->goalService->getGoalById($id);

        $user = Auth::user();
        if (! $user->can('view', $goal)) {
            return ResponseHelper::jsonResponse(false, 'Forbidden.', null, 403);
        }

        $updates = $this->goalService->getProgressUpdates($id);

        return ResponseHelper::jsonResponse(true, 'Progress updates retrieved successfully', $updates);
    }
}
