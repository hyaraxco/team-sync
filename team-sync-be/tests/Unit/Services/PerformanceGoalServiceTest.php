<?php

namespace Tests\Unit\Services;

use App\Models\PerformanceGoal;
use App\Models\PerformanceReview;
use App\Models\PerformanceReviewCycle;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Repositories\PerformanceGoalRepository;
use App\Services\Performance\PerformanceGoalService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PerformanceGoalServiceTest extends TestCase
{
    use RefreshDatabase;

    private PerformanceGoalService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('staff', 'sanctum');

        $this->service = new PerformanceGoalService(new PerformanceGoalRepository);
    }

    public function test_team_goals_use_manager_scope_and_apply_status_filter(): void
    {
        $manager = User::factory()->create();
        $team = Team::factory()->create(['team_lead_id' => $manager->id]);
        $member = StaffMemberProfile::factory()->create();
        $outside = StaffMemberProfile::factory()->create();
        TeamMember::factory()->create(['team_id' => $team->id, 'staff_member_id' => $member->id]);
        $goals = PerformanceGoal::factory()->state(['created_by' => $manager->id, 'assigned_by' => null]);
        $visible = $goals->create(['staff_member_id' => $member->id, 'status' => 'in_progress', 'completed_at' => null]);
        $goals->create(['staff_member_id' => $member->id, 'status' => 'cancelled', 'completed_at' => null]);
        $goals->create(['staff_member_id' => $outside->id, 'status' => 'in_progress', 'completed_at' => null]);

        $results = $this->service->getTeamGoals($manager, ['status' => 'in_progress']);

        $this->assertSame([$visible->id], $results->pluck('id')->all());
    }

    public function test_completion_sets_timestamp_and_reopening_clears_it(): void
    {
        $this->freezeSecond();
        $goal = PerformanceGoal::factory()->create([
            'status' => 'in_progress',
            'completed_at' => null,
            'assigned_by' => null,
        ]);

        $this->service->updateGoal($goal->id, ['status' => 'completed']);
        $goal->refresh();
        $this->assertSame('completed', $goal->status);
        $this->assertTrue($goal->completed_at->equalTo(now()));

        $this->service->updateGoal($goal->id, ['status' => 'in_progress']);
        $goal->refresh();
        $this->assertSame('in_progress', $goal->status);
        $this->assertNull($goal->completed_at);
    }

    public function test_goal_linked_to_a_completed_review_cannot_be_deleted(): void
    {
        $staff = StaffMemberProfile::factory()->create();
        $cycle = PerformanceReviewCycle::factory()->create(['created_by' => $staff->user_id]);
        $review = PerformanceReview::create([
            'cycle_id' => $cycle->id,
            'staff_member_id' => $staff->id,
            'status' => 'completed',
        ]);
        $goal = PerformanceGoal::factory()->create([
            'staff_member_id' => $staff->id,
            'created_by' => $staff->user_id,
            'assigned_by' => null,
            'linked_review_id' => $review->id,
        ]);

        try {
            $this->service->deleteGoal($goal->id);
            $this->fail('Expected deletion to be rejected.');
        } catch (Exception $exception) {
            $this->assertSame('Cannot delete a goal linked to a completed performance review.', $exception->getMessage());
            $this->assertModelExists($goal);
        }
    }
}
