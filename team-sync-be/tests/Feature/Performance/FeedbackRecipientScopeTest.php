<?php

namespace Tests\Feature\Performance;

use App\Models\PerformanceGoal;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class FeedbackRecipientScopeTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
        ]);

        $this->activateTestLicense();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function createUserWithProfile(string $roleName): array
    {
        $user = User::factory()->create();
        $role = Role::findByName($roleName, 'sanctum');
        $user->assignRole($role);

        $profile = StaffMemberProfile::withoutSyncingToSearch(
            fn () => StaffMemberProfile::factory()->create(['user_id' => $user->id])
        );

        return [$user, $profile];
    }

    public function test_manager_receives_only_led_team_members_and_cannot_send_feedback_outside_led_teams(): void
    {
        [$managerUser, $managerProfile] = $this->createUserWithProfile('manager');
        [, $teamMemberProfile] = $this->createUserWithProfile('staff');
        [, $otherStaffProfile] = $this->createUserWithProfile('finance');

        $team = Team::factory()->create(['team_lead_id' => $managerUser->id]);

        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $teamMemberProfile->id,
            'left_at' => null,
        ]);

        Sanctum::actingAs($managerUser);

        $recipients = $this->getJson('/api/v1/performance/feedback/recipients');
        $recipients->assertOk();

        $recipientIds = collect($recipients->json('data'))->pluck('id')->all();
        $this->assertContains($teamMemberProfile->id, $recipientIds);
        $this->assertNotContains($otherStaffProfile->id, $recipientIds);
        $this->assertNotContains($managerProfile->id, $recipientIds);

        $firstRecipient = collect($recipients->json('data'))->firstWhere('id', $teamMemberProfile->id);
        $this->assertNotNull($firstRecipient);
        $this->assertSame(['id', 'code', 'name', 'job_title'], array_keys($firstRecipient));
        $this->assertArrayNotHasKey('phone', $firstRecipient);
        $this->assertArrayNotHasKey('address', $firstRecipient);
        $this->assertArrayNotHasKey('date_of_birth', $firstRecipient);
        $this->assertArrayNotHasKey('identity_number', $firstRecipient);
        $this->assertArrayNotHasKey('npwp', $firstRecipient);
        $this->assertArrayNotHasKey('bank_information', $firstRecipient);

        $this->postJson('/api/v1/performance/feedback', [
            'staff_member_id' => $teamMemberProfile->id,
            'feedback_type' => 'positive',
            'content' => 'Great sprint delivery.',
        ])->assertCreated();

        $this->postJson('/api/v1/performance/feedback', [
            'staff_member_id' => $otherStaffProfile->id,
            'feedback_type' => 'positive',
            'content' => 'Out of scope feedback.',
        ])->assertForbidden();
    }

    public function test_hr_can_list_all_non_self_recipients_and_staff_is_forbidden(): void
    {
        [$hrUser, $hrProfile] = $this->createUserWithProfile('hr');
        [$staffUser, $staffProfile] = $this->createUserWithProfile('staff');
        [, $financeProfile] = $this->createUserWithProfile('finance');

        Sanctum::actingAs($hrUser);

        $hrRecipients = $this->getJson('/api/v1/performance/feedback/recipients');
        $hrRecipients->assertOk();

        $hrRecipientIds = collect($hrRecipients->json('data'))->pluck('id')->all();
        $this->assertContains($staffProfile->id, $hrRecipientIds);
        $this->assertContains($financeProfile->id, $hrRecipientIds);
        $this->assertNotContains($hrProfile->id, $hrRecipientIds);

        Sanctum::actingAs($staffUser);

        $this->getJson('/api/v1/performance/feedback/recipients')->assertForbidden();
    }

    public function test_team_goal_assignees_endpoint_matches_manager_and_hr_scope(): void
    {
        [$managerUser, $managerProfile] = $this->createUserWithProfile('manager');
        [$hrUser, $hrProfile] = $this->createUserWithProfile('hr');
        [$staffUser, $teamMemberProfile] = $this->createUserWithProfile('staff');
        [, $otherProfile] = $this->createUserWithProfile('finance');

        $team = Team::factory()->create(['team_lead_id' => $managerUser->id]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $teamMemberProfile->id,
            'left_at' => null,
        ]);

        Sanctum::actingAs($managerUser);
        $managerResponse = $this->getJson('/api/v1/performance/goals/assignees');
        $managerResponse->assertOk();
        $managerIds = collect($managerResponse->json('data'))->pluck('id')->all();
        $this->assertContains($teamMemberProfile->id, $managerIds);
        $this->assertNotContains($otherProfile->id, $managerIds);
        $this->assertNotContains($managerProfile->id, $managerIds);

        $first = collect($managerResponse->json('data'))->firstWhere('id', $teamMemberProfile->id);
        $this->assertSame(['id', 'code', 'name', 'job_title'], array_keys($first));

        Sanctum::actingAs($hrUser);
        $hrResponse = $this->getJson('/api/v1/performance/goals/assignees');
        $hrResponse->assertOk();
        $hrIds = collect($hrResponse->json('data'))->pluck('id')->all();
        $this->assertContains($teamMemberProfile->id, $hrIds);
        $this->assertContains($otherProfile->id, $hrIds);
        $this->assertNotContains($hrProfile->id, $hrIds);

        Sanctum::actingAs($staffUser);
        $this->getJson('/api/v1/performance/goals/assignees')->assertForbidden();
    }

    public function test_feedback_linked_goal_must_belong_to_selected_recipient(): void
    {
        [$managerUser] = $this->createUserWithProfile('manager');
        [, $teamMemberProfile] = $this->createUserWithProfile('staff');
        [, $otherProfile] = $this->createUserWithProfile('finance');

        $team = Team::factory()->create(['team_lead_id' => $managerUser->id]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $teamMemberProfile->id,
            'left_at' => null,
        ]);

        $recipientGoal = PerformanceGoal::factory()->create([
            'staff_member_id' => $teamMemberProfile->id,
            'created_by' => $managerUser->id,
        ]);
        $foreignGoal = PerformanceGoal::factory()->create([
            'staff_member_id' => $otherProfile->id,
            'created_by' => $managerUser->id,
        ]);

        Sanctum::actingAs($managerUser);

        $this->postJson('/api/v1/performance/feedback', [
            'staff_member_id' => $teamMemberProfile->id,
            'feedback_type' => 'positive',
            'content' => 'Linked to own goal.',
            'linked_goal_id' => $recipientGoal->id,
        ])->assertCreated();

        $this->postJson('/api/v1/performance/feedback', [
            'staff_member_id' => $teamMemberProfile->id,
            'feedback_type' => 'positive',
            'content' => 'Linked to foreign goal.',
            'linked_goal_id' => $foreignGoal->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('linked_goal_id');
    }

    public function test_team_goals_endpoint_filters_by_staff_member_id_within_role_scope(): void
    {
        [$managerUser] = $this->createUserWithProfile('manager');
        [, $teamMemberProfile] = $this->createUserWithProfile('staff');
        [, $otherProfile] = $this->createUserWithProfile('finance');

        $team = Team::factory()->create(['team_lead_id' => $managerUser->id]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $teamMemberProfile->id,
            'left_at' => null,
        ]);

        $memberGoal = PerformanceGoal::factory()->create([
            'staff_member_id' => $teamMemberProfile->id,
            'created_by' => $managerUser->id,
        ]);
        PerformanceGoal::factory()->create([
            'staff_member_id' => $otherProfile->id,
            'created_by' => $managerUser->id,
        ]);

        Sanctum::actingAs($managerUser);

        $inScope = $this->getJson("/api/v1/performance/goals/team-goals?staff_member_id={$teamMemberProfile->id}");
        $inScope->assertOk();
        $this->assertSame([$memberGoal->id], collect($inScope->json('data.data'))->pluck('id')->all());

        $outOfScope = $this->getJson("/api/v1/performance/goals/team-goals?staff_member_id={$otherProfile->id}");
        $outOfScope->assertOk();
        $this->assertSame([], $outOfScope->json('data.data'));
    }

    public function test_linkable_goals_endpoint_returns_complete_scoped_goals_without_pagination_cap(): void
    {
        [$managerUser] = $this->createUserWithProfile('manager');
        [, $teamMemberProfile] = $this->createUserWithProfile('staff');
        [, $otherProfile] = $this->createUserWithProfile('finance');

        $team = Team::factory()->create(['team_lead_id' => $managerUser->id]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $teamMemberProfile->id,
            'left_at' => null,
        ]);

        $memberGoal = PerformanceGoal::factory()->create([
            'staff_member_id' => $teamMemberProfile->id,
            'created_by' => $managerUser->id,
        ]);
        PerformanceGoal::factory()->create([
            'staff_member_id' => $otherProfile->id,
            'created_by' => $managerUser->id,
        ]);

        Sanctum::actingAs($managerUser);

        $inScope = $this->getJson("/api/v1/performance/goals/linkable?staff_member_id={$teamMemberProfile->id}");
        $inScope->assertOk();
        $this->assertSame([$memberGoal->id], collect($inScope->json('data'))->pluck('id')->all());
        $this->assertSame(['id', 'staff_member_id', 'title', 'status'], array_keys($inScope->json('data.0')));

        $outOfScope = $this->getJson("/api/v1/performance/goals/linkable?staff_member_id={$otherProfile->id}");
        $outOfScope->assertOk();
        $this->assertSame([], $outOfScope->json('data'));
    }
}
