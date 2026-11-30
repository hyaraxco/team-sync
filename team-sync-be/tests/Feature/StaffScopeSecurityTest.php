<?php

namespace Tests\Feature;

use App\Models\JobInformation;
use App\Models\Meeting;
use App\Models\ProjectTask;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffScopeSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $staffUser;

    private User $managerUser;

    private StaffMemberProfile $staffProfile;

    private StaffMemberProfile $otherProfile;

    private Team $staffTeam;

    private Team $otherTeam;

    protected function setUp(): void
    {
        parent::setUp();

        // Create permissions
        $permissions = [
            'profile-view', 'meeting-list', 'meeting-menu',
        ];
        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }

        // Create roles
        $staffRole = Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'sanctum']);
        $managerRole = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);

        $staffRole->syncPermissions(['profile-view', 'meeting-list', 'meeting-menu']);
        $managerRole->syncPermissions(['profile-view', 'meeting-list', 'meeting-menu']);

        // Create users
        $this->staffUser = User::factory()->create();
        $this->staffUser->assignRole('staff');

        User::factory()->create();
        $this->managerUser = User::factory()->create();
        $this->managerUser->assignRole('manager');

        // Create profiles
        $this->staffProfile = StaffMemberProfile::factory()->create(['user_id' => $this->staffUser->id]);
        $this->otherProfile = StaffMemberProfile::factory()->create(['user_id' => $this->managerUser->id]);

        // Create teams
        $this->staffTeam = Team::factory()->create();
        $this->otherTeam = Team::factory()->create();

        // Assign staff to staffTeam
        TeamMember::create([
            'team_id' => $this->staffTeam->id,
            'staff_member_id' => $this->staffProfile->id,
            'joined_at' => now(),
        ]);

        TeamMember::create([
            'team_id' => $this->staffTeam->id,
            'staff_member_id' => $this->otherProfile->id,
            'joined_at' => now(),
        ]);
    }

    // ─── Performance Statistics ──────────────────────────────────────────

    public function test_staff_cannot_view_other_employee_performance_statistics(): void
    {
        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson("/api/v1/staff-members/{$this->otherProfile->id}/performance-statistics");

        $response->assertStatus(403);
        $response->assertJson(['message' => 'You can only view your own performance statistics.']);
    }

    public function test_staff_can_view_own_performance_statistics(): void
    {
        $this->assertPerformanceStatistics($this->staffUser, $this->staffProfile);
    }

    public function test_manager_cannot_view_employee_in_a_team_they_do_not_lead(): void
    {
        $this->otherTeam->update(['team_lead_id' => $this->managerUser->id]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/staff-members/{$this->staffProfile->id}/performance-statistics")
            ->assertForbidden();
    }

    public function test_manager_can_view_own_performance_statistics_without_leading_a_team(): void
    {
        $this->assertPerformanceStatistics($this->managerUser, $this->otherProfile);
    }

    public function test_manager_can_view_employee_through_active_team_membership(): void
    {
        $this->staffTeam->update(['team_lead_id' => $this->managerUser->id]);
        JobInformation::factory()->active()->create([
            'staff_member_id' => $this->staffProfile->id,
            'team_id' => $this->otherTeam->id,
        ]);

        $this->assertNotSame($this->managerUser->id, $this->otherProfile->id);
        $this->assertPerformanceStatistics($this->managerUser, $this->staffProfile);
    }

    public function test_manager_can_view_employee_through_current_job_information(): void
    {
        $this->staffTeam->update(['team_lead_id' => $this->managerUser->id]);
        $this->staffProfile->teamMembers()->update(['left_at' => now()]);
        JobInformation::factory()->active()->create([
            'staff_member_id' => $this->staffProfile->id,
            'team_id' => $this->staffTeam->id,
        ]);

        $this->assertPerformanceStatistics($this->managerUser, $this->staffProfile);
    }

    public function test_manager_cannot_view_former_team_member_with_current_job_in_another_team(): void
    {
        $this->staffTeam->update(['team_lead_id' => $this->managerUser->id]);
        $this->staffProfile->teamMembers()->update(['left_at' => now()->subDay()]);
        JobInformation::factory()->active()->create([
            'staff_member_id' => $this->staffProfile->id,
            'team_id' => $this->otherTeam->id,
        ]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/staff-members/{$this->staffProfile->id}/performance-statistics")
            ->assertForbidden();
    }

    public function test_manager_cannot_view_employee_through_deleted_job_information(): void
    {
        $this->staffTeam->update(['team_lead_id' => $this->managerUser->id]);
        $this->staffProfile->teamMembers()->update(['left_at' => now()->subDay()]);
        JobInformation::factory()->active()->create([
            'staff_member_id' => $this->staffProfile->id,
            'team_id' => $this->staffTeam->id,
        ])->delete();

        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/staff-members/{$this->staffProfile->id}/performance-statistics")
            ->assertForbidden();
    }

    public function test_hr_and_superadmin_can_view_company_wide_statistics_without_a_profile(): void
    {
        foreach (['hr', 'superadmin'] as $roleName) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'sanctum']);
            $role->givePermissionTo('profile-view');
            $user = User::factory()->create();
            $user->assignRole($role);

            $this->assertPerformanceStatistics($user, $this->staffProfile);
        }
    }

    public function test_hr_and_superadmin_override_manager_team_scope(): void
    {
        foreach (['hr', 'superadmin'] as $roleName) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'sanctum']);
            $this->managerUser->syncRoles(['manager', $role]);

            $this->assertPerformanceStatistics($this->managerUser, $this->staffProfile);
        }
    }

    public function test_finance_can_view_only_own_performance_statistics_even_when_leading_a_team(): void
    {
        $role = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'sanctum']);
        $role->givePermissionTo('profile-view');
        $this->staffUser->syncRoles([$role]);
        $this->staffTeam->update(['team_lead_id' => $this->staffUser->id]);

        $this->assertPerformanceStatistics($this->staffUser, $this->staffProfile);
        $this->getJson("/api/v1/staff-members/{$this->otherProfile->id}/performance-statistics")
            ->assertForbidden();
    }

    private function assertPerformanceStatistics(User $viewer, StaffMemberProfile $employee): void
    {
        if (! $employee->assignedTasks()->exists()) {
            ProjectTask::factory()->create([
                'assignee_id' => $employee->id,
                'status' => 'done',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/staff-members/{$employee->id}/performance-statistics")
            ->assertOk()
            ->assertJsonPath('data', [
                'tasks_completed' => 1,
                'attendance_rate' => 0,
                'projects_count' => 0,
                'performance_score' => 50,
            ]);
    }

    // ─── Meeting Scope ──────────────────────────────────────────────────

    public function test_staff_cannot_view_meeting_from_other_team(): void
    {
        $meeting = Meeting::factory()->create();
        $meeting->teams()->attach($this->otherTeam->id);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson("/api/v1/meetings/{$meeting->id}");

        $response->assertStatus(403);
        $response->assertJson(['message' => 'You do not have access to this meeting.']);
    }

    public function test_staff_can_view_meeting_from_own_team(): void
    {
        $meeting = Meeting::factory()->create();
        $meeting->teams()->attach($this->staffTeam->id);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson("/api/v1/meetings/{$meeting->id}");

        $response->assertStatus(200);
    }


    public function test_manager_can_view_only_meetings_in_active_teams(): void
    {
        $this->otherProfile->teamMembers()->where('team_id', $this->staffTeam->id)->update([
            'left_at' => null,
            'joined_at' => now(),
        ]);
        $ownMeeting = Meeting::factory()->create(['title' => 'Manager Own Team']);
        $ownMeeting->teams()->attach($this->staffTeam->id);
        $outsideMeeting = Meeting::factory()->create(['title' => 'Manager Outside Team']);
        $outsideMeeting->teams()->attach($this->otherTeam->id);

        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/meetings/{$ownMeeting->id}")->assertOk();
        $this->getJson("/api/v1/meetings/{$outsideMeeting->id}")
            ->assertForbidden()
            ->assertJson(['message' => 'You do not have access to this meeting.']);

        $titles = collect($this->getJson('/api/v1/meetings')->assertOk()->json('data.data'))
            ->pluck('title');
        $this->assertContains('Manager Own Team', $titles);
        $this->assertNotContains('Manager Outside Team', $titles);
    }


    public function test_staff_meetings_index_only_shows_own_team_meetings(): void
    {
        // Meeting for staff's team
        $ownMeeting = Meeting::factory()->create(['title' => 'Own Team Meeting']);
        $ownMeeting->teams()->attach($this->staffTeam->id);

        // Meeting for other team
        $otherMeeting = Meeting::factory()->create(['title' => 'Other Team Meeting']);
        $otherMeeting->teams()->attach($this->otherTeam->id);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson('/api/v1/meetings');

        $response->assertStatus(200);
        $data = $response->json('data.data');

        $titles = collect($data)->pluck('title')->toArray();
        $this->assertContains('Own Team Meeting', $titles);
        $this->assertNotContains('Other Team Meeting', $titles);
    }

    public function test_staff_upcoming_meetings_only_shows_own_team(): void
    {
        // Upcoming meeting for staff's team
        $ownMeeting = Meeting::factory()->create([
            'title' => 'Own Upcoming',
            'scheduled_at' => now()->addDays(1),
        ]);
        $ownMeeting->teams()->attach($this->staffTeam->id);

        // Upcoming meeting for other team
        $otherMeeting = Meeting::factory()->create([
            'title' => 'Other Upcoming',
            'scheduled_at' => now()->addDays(2),
        ]);
        $otherMeeting->teams()->attach($this->otherTeam->id);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson('/api/v1/meetings/upcoming');

        $response->assertStatus(200);
        $data = $response->json('data');

        $titles = collect($data)->pluck('title')->toArray();
        $this->assertContains('Own Upcoming', $titles);
        $this->assertNotContains('Other Upcoming', $titles);
    }
}
