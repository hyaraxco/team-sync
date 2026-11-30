<?php

namespace Tests\Feature\Project;

use App\Enums\Department;
use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\ProjectPriority;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Enums\TeamStatus;
use App\Enums\WorkLocation;
use App\Models\Project;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Policies\ProjectPolicy;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProjectPolicyGapTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Project $project;

    private User $managerUser;

    private User $hrUser;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scout.driver', null);

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
            RolePermissionSeeder::class,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->team = Team::create([
            'name' => 'Engineering',
            'expected_size' => 5,
            'description' => 'Engineering team',
            'icon' => 'team-icons/activity.png',
            'status' => TeamStatus::ACTIVE->value,
            'department' => Department::DEVELOPMENT->value,
            'responsibilities' => ['development'],
        ]);

        [$this->managerUser] = $this->makeUser('manager', 'Manager', 'manager@test.com', $this->team, 'senior');
        [$this->hrUser] = $this->makeUser('hr', 'HR', 'hr@test.com', $this->team, 'mid');
        [$leaderUser, $leaderProfile] = $this->makeUser('staff', 'Leader', 'leader@test.com', $this->team, 'senior');

        $this->project = Project::create([
            'name' => 'Policy Test Project',
            'type' => ProjectType::WEB_DEVELOPMENT->value,
            'priority' => ProjectPriority::HIGH->value,
            'status' => ProjectStatus::ACTIVE->value,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(3)->toDateString(),
            'description' => 'Test project for policy.',
            'project_leader_id' => $leaderProfile->id,
        ]);
        $this->project->teams()->sync([$this->team->id => ['assigned_at' => now()]]);
    }

    // ─── HR cannot update project (isPrivilegedRole fix) ─────────────────

    public function test_hr_cannot_update_project(): void
    {
        Sanctum::actingAs($this->hrUser);

        $response = $this->putJson('/api/v1/projects/'.$this->project->id, [
            'name' => 'HR Attempted Rename',
            'type' => ProjectType::WEB_DEVELOPMENT->value,
            'priority' => ProjectPriority::HIGH->value,
            'status' => ProjectStatus::ACTIVE->value,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(3)->toDateString(),
            'description' => 'HR trying to edit.',
        ]);

        $response->assertForbidden();
        $this->assertSame('Policy Test Project', $this->project->fresh()->name);
    }

    public function test_manager_can_update_project(): void
    {
        Sanctum::actingAs($this->managerUser);

        $response = $this->putJson('/api/v1/projects/'.$this->project->id, [
            'name' => 'Manager Renamed Project',
            'type' => ProjectType::WEB_DEVELOPMENT->value,
            'priority' => ProjectPriority::HIGH->value,
            'status' => ProjectStatus::ACTIVE->value,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonths(3)->toDateString(),
            'description' => 'Manager editing project.',
        ]);

        $response->assertOk()->assertJsonPath('data.name', 'Manager Renamed Project');
        $this->assertSame('Manager Renamed Project', $this->project->fresh()->name);
    }

    public function test_completion_updates_preserve_timestamp_until_project_is_reopened(): void
    {
        Sanctum::actingAs($this->managerUser);
        $url = '/api/v1/projects/'.$this->project->id;
        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(17, 0));

        $this->putJson($url, ['status' => ProjectStatus::COMPLETED->value])
            ->assertOk()->assertJsonPath('data.status', ProjectStatus::COMPLETED->value);
        $this->assertSame('2026-11-10 17:00:00', $this->project->fresh()->completed_at->toDateTimeString());

        $this->travelTo(now()->addDay()->setTime(9, 0));
        $this->putJson($url, [
            'status' => ProjectStatus::COMPLETED->value,
            'name' => 'Edited after completion',
        ])->assertOk()->assertJsonPath('data.name', 'Edited after completion');
        $this->assertSame('2026-11-10 17:00:00', $this->project->fresh()->completed_at->toDateTimeString());

        $this->putJson($url, ['status' => ProjectStatus::ACTIVE->value])
            ->assertOk()->assertJsonPath('data.status', ProjectStatus::ACTIVE->value);
        $this->assertNull($this->project->fresh()->completed_at);

        $this->travelTo(now()->addDay()->setTime(10, 0));
        $this->putJson($url, ['status' => ProjectStatus::COMPLETED->value])
            ->assertOk()->assertJsonPath('data.status', ProjectStatus::COMPLETED->value);
        $this->assertSame('2026-11-12 10:00:00', $this->project->fresh()->completed_at->toDateTimeString());
    }

    public static function privilegedRoles(): array
    {
        return [['superadmin'], ['manager']];
    }

    #[DataProvider('privilegedRoles')]
    public function test_privileged_non_members_can_create_read_update_and_delete_projects(string $role): void
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        $this->assertTrue(app(ProjectPolicy::class)->view($user, $this->project)->allowed());
        $this->getJson('/api/v1/projects/'.$this->project->id)
            ->assertOk()->assertJsonPath('data.id', $this->project->id);

        $response = $this->postJson('/api/v1/projects', [
            'name' => 'Created by '.$role,
            'type' => ProjectType::WEB_DEVELOPMENT->value,
            'priority' => ProjectPriority::HIGH->value,
            'status' => ProjectStatus::ACTIVE->value,
            'start_date' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.name', 'Created by '.$role);
        $id = $response->json('data.id');
        $this->assertDatabaseHas('projects', ['id' => $id, 'name' => 'Created by '.$role]);

        $this->putJson('/api/v1/projects/'.$this->project->id, ['name' => 'Renamed by '.$role])
            ->assertOk()->assertJsonPath('data.name', 'Renamed by '.$role);
        $this->assertSame('Renamed by '.$role, $this->project->fresh()->name);

        $this->deleteJson('/api/v1/projects/'.$id)->assertOk();
        $this->assertSoftDeleted('projects', ['id' => $id]);
    }

    public static function nonPrivilegedRoles(): array
    {
        return [['staff'], ['hr'], ['finance']];
    }

    #[DataProvider('nonPrivilegedRoles')]
    public function test_non_privileged_outsiders_cannot_mutate_projects_or_bypass_policy(string $role): void
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        $policy = app(ProjectPolicy::class);
        $this->assertTrue($policy->view($user, $this->project)->denied());
        $this->assertTrue($policy->create($user)->denied());
        $this->assertTrue($policy->update($user, $this->project)->denied());
        $this->assertTrue($policy->delete($user, $this->project)->denied());

        // HR retains read-only access through middleware, not privileged policy status.
        if ($role === 'hr') {
            $this->getJson('/api/v1/projects/'.$this->project->id)
                ->assertOk()->assertJsonPath('data.id', $this->project->id);
        } else {
            $this->getJson('/api/v1/projects/'.$this->project->id)->assertForbidden();
        }
        $this->postJson('/api/v1/projects', [
            'name' => 'Forbidden project',
            'type' => ProjectType::WEB_DEVELOPMENT->value,
            'priority' => ProjectPriority::HIGH->value,
            'status' => ProjectStatus::ACTIVE->value,
            'start_date' => now()->toDateString(),
        ])->assertForbidden();
        $this->putJson('/api/v1/projects/'.$this->project->id, ['name' => 'Forbidden rename'])
            ->assertForbidden();
        $this->deleteJson('/api/v1/projects/'.$this->project->id)->assertForbidden();
        $this->assertDatabaseMissing('projects', ['name' => 'Forbidden project']);
        $this->assertSame('Policy Test Project', $this->project->fresh()->name);
        $this->assertNotSoftDeleted($this->project);
    }

    public function test_staff_leader_policy_allows_read_and_update_but_not_create_or_delete(): void
    {
        $leader = $this->project->projectLeader->user;
        $policy = app(ProjectPolicy::class);

        $this->assertTrue($policy->view($leader, $this->project)->allowed());
        $this->assertTrue($policy->update($leader, $this->project)->allowed());
        $this->assertTrue($policy->create($leader)->denied());
        $this->assertTrue($policy->delete($leader, $this->project)->denied());
        Sanctum::actingAs($leader);
        $this->getJson('/api/v1/projects/'.$this->project->id)
            ->assertOk()->assertJsonPath('data.id', $this->project->id);
        // The project-edit route permission still denies staff, even a project leader.
        $this->putJson('/api/v1/projects/'.$this->project->id, ['name' => 'Forbidden rename'])
            ->assertForbidden();
        $this->assertSame('Policy Test Project', $this->project->fresh()->name);
    }

    private function makeUser(string $role, string $name, string $email, Team $team, string $seniority): array
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
        ]);
        $user->assignRole($role);

        $profile = StaffMemberProfile::factory()->forUser($user)->create([
            'seniority_level' => $seniority,
        ]);

        $profile->jobInformation()->create([
            'staff_member_id' => $profile->id,
            'job_title' => 'Engineer',
            'team_id' => $team->id,
            'status' => JobStatus::ACTIVE->value,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'work_location' => WorkLocation::OFFICE->value,
            'start_date' => now()->subYear()->toDateString(),
            'monthly_salary' => 10000000,
        ]);

        TeamMember::create([
            'team_id' => $team->id,
            'staff_member_id' => $profile->id,
            'joined_at' => now()->subYear(),
        ]);

        return [$user, $profile];
    }
}
