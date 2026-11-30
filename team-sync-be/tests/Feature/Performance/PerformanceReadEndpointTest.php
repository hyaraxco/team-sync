<?php

namespace Tests\Feature\Performance;

use App\Models\PerformanceFeedback;
use App\Models\PerformanceGoal;
use App\Models\PerformanceGoalUpdate;
use App\Models\PerformanceReview;
use App\Models\PerformanceReviewCycle;
use App\Models\PerformanceReviewSection;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class PerformanceReadEndpointTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->activateTestLicense();
    }

    public function test_my_goals_returns_only_goals_owned_by_the_caller(): void
    {
        $owner = $this->staffProfile();
        $coworker = $this->staffProfile();
        $own = $this->goalFor($owner, $coworker);
        $this->goalFor($coworker, $owner);

        Sanctum::actingAs($owner->user);
        $url = '/api/v1/performance/goals/my-goals';
        $this->getJson($url)->assertForbidden();

        $this->grant($owner->user, 'goal-create-own');
        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $own->id);
    }

    public function test_goal_updates_returns_only_updates_for_the_requested_goal(): void
    {
        $owner = $this->staffProfile();
        $coworker = $this->staffProfile();
        $goal = $this->goalFor($owner);
        $otherGoal = $this->goalFor($owner);
        $ownerUpdate = PerformanceGoalUpdate::create([
            'goal_id' => $goal->id,
            'updated_by' => $owner->user_id,
            'update_type' => 'completion',
            'completion_percentage' => 25,
        ]);
        $coworkerUpdate = PerformanceGoalUpdate::create([
            'goal_id' => $goal->id,
            'updated_by' => $coworker->user_id,
            'update_type' => 'completion',
            'completion_percentage' => 50,
        ]);
        PerformanceGoalUpdate::create([
            'goal_id' => $otherGoal->id,
            'updated_by' => $owner->user_id,
            'update_type' => 'completion',
            'completion_percentage' => 75,
        ]);

        $url = "/api/v1/performance/goals/{$goal->id}/updates";
        Sanctum::actingAs($owner->user);
        $this->getJson($url)->assertForbidden();

        $this->grant($owner->user, 'goal-create-own');
        $response = $this->getJson($url)->assertOk();
        $this->assertEqualsCanonicalizing(
            [$ownerUpdate->id, $coworkerUpdate->id],
            array_column($response->json('data'), 'id'),
        );

        $this->grant($coworker->user, 'goal-create-own');
        Sanctum::actingAs($coworker->user);
        $this->getJson($url)->assertForbidden();
    }

    public function test_given_feedback_returns_feedback_authored_by_the_caller_not_received_by_them(): void
    {
        $giver = $this->staffProfile();
        $recipient = $this->staffProfile();
        $given = PerformanceFeedback::create([
            'given_by' => $giver->id,
            'staff_member_id' => $recipient->id,
            'feedback_type' => 'positive',
            'content' => 'Your handoff notes helped the team.',
            'is_private' => true,
        ]);
        PerformanceFeedback::create([
            'given_by' => $recipient->id,
            'staff_member_id' => $giver->id,
            'feedback_type' => 'positive',
            'content' => 'Thanks for helping with the handoff.',
        ]);

        $this->grant($giver->user, 'performance-menu');
        Sanctum::actingAs($giver->user);
        $url = '/api/v1/performance/feedback/given';
        $this->getJson($url)->assertForbidden();

        $this->grant($giver->user, 'feedback-give');
        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $given->id);
    }

    public function test_my_reviews_returns_reviews_about_the_caller_not_assigned_to_them(): void
    {
        $employee = $this->staffProfile();
        $coworker = $this->staffProfile();
        $cycle = PerformanceReviewCycle::factory()->active()->create(['created_by' => $coworker->user_id]);
        $own = PerformanceReview::create([
            'cycle_id' => $cycle->id,
            'staff_member_id' => $employee->id,
            'reviewer_id' => $coworker->id,
            'status' => 'pending_manager',
        ]);
        PerformanceReview::create([
            'cycle_id' => $cycle->id,
            'staff_member_id' => $coworker->id,
            'reviewer_id' => $employee->id,
            'status' => 'pending_manager',
        ]);

        $this->grant($employee->user, 'review-manager-submit');
        Sanctum::actingAs($employee->user);
        $url = '/api/v1/performance/reviews/my-reviews';
        $this->getJson($url)->assertForbidden();

        $this->grant($employee->user, 'review-self-submit');
        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $own->id);
    }

    public function test_team_reviews_returns_assigned_reviews_not_all_reviews_in_a_led_team(): void
    {
        $reviewer = $this->staffProfile();
        $teamMember = $this->staffProfile();
        $assignedEmployee = $this->staffProfile();
        $team = Team::factory()->create(['team_lead_id' => $reviewer->user_id, 'status' => 'active']);
        TeamMember::factory()->forTeam($team)->forEmployee($teamMember)->create();
        $cycle = PerformanceReviewCycle::factory()->active()->create(['created_by' => $reviewer->user_id]);
        $assigned = PerformanceReview::create([
            'cycle_id' => $cycle->id,
            'staff_member_id' => $assignedEmployee->id,
            'reviewer_id' => $reviewer->id,
            'status' => 'pending_manager',
        ]);
        PerformanceReview::create([
            'cycle_id' => $cycle->id,
            'staff_member_id' => $teamMember->id,
            'reviewer_id' => $assignedEmployee->id,
            'status' => 'pending_manager',
        ]);

        $this->grant($reviewer->user, 'review-self-submit');
        Sanctum::actingAs($reviewer->user);
        $url = '/api/v1/performance/reviews/team-reviews';
        $this->getJson($url)->assertForbidden();

        $this->grant($reviewer->user, 'review-manager-submit');
        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $assigned->id);
    }

    public function test_review_sections_returns_only_active_sections_in_configured_order(): void
    {
        $second = PerformanceReviewSection::create(['name' => 'Collaboration', 'weight' => 40, 'order' => 3, 'is_active' => true]);
        PerformanceReviewSection::create(['name' => 'Archived section', 'weight' => 10, 'order' => 2, 'is_active' => false]);
        $first = PerformanceReviewSection::create(['name' => 'Delivery', 'weight' => 60, 'order' => 1, 'is_active' => true]);

        $user = User::factory()->create();
        $this->grant($user, 'review-manager-submit');
        Sanctum::actingAs($user);
        $url = '/api/v1/performance/reviews/sections';
        $this->getJson($url)->assertForbidden();

        $this->grant($user, 'review-self-submit');
        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id);
    }

    private function staffProfile(): StaffMemberProfile
    {
        $user = User::factory()->create();

        return StaffMemberProfile::withoutSyncingToSearch(fn () => StaffMemberProfile::factory()->forUser($user)->create());
    }

    private function goalFor(StaffMemberProfile $owner, ?StaffMemberProfile $assigner = null): PerformanceGoal
    {
        return PerformanceGoal::factory()->create([
            'staff_member_id' => $owner->id,
            'created_by' => $assigner?->user_id ?? $owner->user_id,
            'assigned_by' => $assigner?->id,
        ]);
    }

    private function grant(User $user, string $permission): void
    {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'sanctum'));
    }
}
