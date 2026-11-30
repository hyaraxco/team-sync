<?php

namespace Tests\Feature\StaffMember;

use App\Models\JobInformation;
use App\Models\Project;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MyTeamReadEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_members_returns_only_current_members_of_the_assigned_team(): void
    {
        $team = Team::factory()->create(['name' => 'Delivery']);
        $otherTeam = Team::factory()->create(['name' => 'Operations']);
        [$employee, $teammate, $formerTeammate, $outsider] = StaffMemberProfile::withoutSyncingToSearch(
            fn () => StaffMemberProfile::factory()->count(4)->create()
        );

        JobInformation::factory()->forEmployee($employee)->forTeam($team)->create();
        $ownMembership = TeamMember::factory()->forTeam($team)->forEmployee($employee)->create([
            'joined_at' => '2026-01-01',
        ]);
        $teammateMembership = TeamMember::factory()->forTeam($team)->forEmployee($teammate)->create([
            'joined_at' => '2026-01-02',
        ]);
        TeamMember::factory()->forTeam($team)->forEmployee($formerTeammate)->create([
            'joined_at' => '2026-01-03',
            'left_at' => '2026-01-04',
        ]);
        TeamMember::factory()->forTeam($otherTeam)->forEmployee($outsider)->create([
            'joined_at' => '2026-01-04',
        ]);

        Sanctum::actingAs($employee->user);

        $this->getJson('/api/v1/my-team/members')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $teammateMembership->id)
            ->assertJsonPath('data.0.staff_member.id', $teammate->id)
            ->assertJsonPath('data.0.staff_member.user.name', $teammate->user->name)
            ->assertJsonPath('data.1.id', $ownMembership->id)
            ->assertJsonPath('data.1.staff_member.id', $employee->id);
    }

    public function test_projects_returns_only_projects_for_the_active_team_when_no_team_is_assigned(): void
    {
        $team = Team::factory()->create(['name' => 'Delivery']);
        $previousTeam = Team::factory()->create(['name' => 'Operations']);
        $employee = StaffMemberProfile::withoutSyncingToSearch(
            fn () => StaffMemberProfile::factory()->create()
        );
        TeamMember::factory()->forTeam($team)->forEmployee($employee)->create([
            'joined_at' => '2026-01-01',
        ]);
        TeamMember::factory()->forTeam($previousTeam)->forEmployee($employee)->create([
            'joined_at' => '2026-01-02',
            'left_at' => '2026-01-03',
        ]);

        $project = Project::factory()->create([
            'name' => 'Inventory rollout',
            'project_leader_id' => $employee->id,
        ]);
        $team->projects()->attach($project);

        $otherProject = Project::factory()->create([
            'name' => 'Operations portal',
            'project_leader_id' => $employee->id,
        ]);
        $previousTeam->projects()->attach($otherProject);

        Sanctum::actingAs($employee->user);

        $this->getJson('/api/v1/my-team/projects')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $project->id)
            ->assertJsonPath('data.0.name', 'Inventory rollout')
            ->assertJsonPath('data.0.teams.0.id', $team->id);
    }

    public function test_employee_without_a_team_gets_not_found_for_members(): void
    {
        $employee = StaffMemberProfile::withoutSyncingToSearch(
            fn () => StaffMemberProfile::factory()->create()
        );
        Sanctum::actingAs($employee->user);

        $this->getJson('/api/v1/my-team/members')
            ->assertNotFound()
            ->assertJsonPath('message', 'You are not assigned to any team');
    }
}
