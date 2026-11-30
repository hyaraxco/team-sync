<?php

namespace Tests\Feature\Project;

use App\Models\JobInformation;
use App\Models\Project;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProjectLeaderEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private StaffMemberProfile $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scout.driver', null);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);

        $team = Team::factory()->create(['team_lead_id' => null]);
        $leader = StaffMemberProfile::factory()->create(['seniority_level' => 'senior']);
        $this->candidate = StaffMemberProfile::factory()->create(['seniority_level' => 'mid']);
        foreach ([$leader, $this->candidate] as $profile) {
            JobInformation::factory()->create(['staff_member_id' => $profile->id, 'team_id' => $team->id, 'status' => 'active']);
        }
        $this->project = Project::factory()->create(['project_leader_id' => $leader->id]);
        $this->project->teams()->attach($team->id, ['assigned_at' => now()]);
    }

    public function test_superadmin_can_list_exact_active_candidates_and_reassign_leader(): void
    {
        $outsider = StaffMemberProfile::factory()->create(['seniority_level' => 'mid']);
        JobInformation::factory()->create(['staff_member_id' => $outsider->id, 'status' => 'active']);
        $inactive = StaffMemberProfile::factory()->create(['seniority_level' => 'mid']);
        JobInformation::factory()->create([
            'staff_member_id' => $inactive->id,
            'team_id' => $this->project->teams->sole()->id,
            'status' => 'resigned',
        ]);
        $user = User::factory()->create();
        $user->assignRole('superadmin');
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/projects/'.$this->project->id.'/eligible-leaders?seniority_level=MID')
            ->assertOk()->assertJsonPath('data.warning', null);
        $this->assertSame([$this->candidate->id], array_column($response->json('data.members'), 'id'));

        $this->putJson('/api/v1/projects/'.$this->project->id.'/leader', ['project_leader_id' => $this->candidate->id])
            ->assertOk()->assertJsonPath('data.leader.id', $this->candidate->id);
        $this->assertSame($this->candidate->id, $this->project->fresh()->project_leader_id);
    }

    public function test_regular_project_update_returns_the_new_leader_relation(): void
    {
        $user = User::factory()->create();
        $user->assignRole('manager');
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/projects/'.$this->project->id, ['project_leader_id' => $this->candidate->id])
            ->assertOk()->assertJsonPath('data.leader.id', $this->candidate->id);
        $this->assertSame($this->candidate->id, $this->project->fresh()->project_leader_id);
    }

    public static function invalidLeaders(): array
    {
        return [[[]], [['project_leader_id' => 'invalid']], [['project_leader_id' => 999999]]];
    }

    #[DataProvider('invalidLeaders')]
    public function test_leader_validation_preserves_existing_assignment(array $payload): void
    {
        $leaderId = $this->project->project_leader_id;
        $user = User::factory()->create();
        $user->assignRole('manager');
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/projects/'.$this->project->id.'/leader', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('project_leader_id');
        $this->assertSame($leaderId, $this->project->fresh()->project_leader_id);
    }

    public function test_former_member_without_current_job_team_is_not_eligible_or_assignable(): void
    {
        $teamId = $this->project->teams->sole()->id;
        $this->candidate->jobInformation()->update(['team_id' => null]);
        TeamMember::factory()->create([
            'team_id' => $teamId,
            'staff_member_id' => $this->candidate->id,
            'left_at' => now()->subDay(),
        ]);
        $user = User::factory()->create();
        $user->assignRole('manager');
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/projects/'.$this->project->id.'/eligible-leaders')->assertOk();
        $this->assertSame([$this->project->project_leader_id], array_column($response->json('data.members'), 'id'));
        $this->putJson('/api/v1/projects/'.$this->project->id.'/leader', ['project_leader_id' => $this->candidate->id])
            ->assertUnprocessable();
        $this->assertSame($this->project->project_leader_id, $this->project->fresh()->project_leader_id);
    }

    public function test_manager_gets_not_found_for_both_endpoints_on_missing_project(): void
    {
        $user = User::factory()->create();
        $user->assignRole('manager');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/projects/999999/eligible-leaders')->assertNotFound();
        $this->putJson('/api/v1/projects/999999/leader', ['project_leader_id' => $this->candidate->id])->assertNotFound();
    }

    public function test_guests_cannot_read_candidates_or_change_leader(): void
    {
        $this->getJson('/api/v1/projects/'.$this->project->id.'/eligible-leaders')->assertUnauthorized();
        $this->putJson('/api/v1/projects/'.$this->project->id.'/leader', ['project_leader_id' => $this->candidate->id])
            ->assertUnauthorized();
        $this->assertSame($this->project->project_leader_id, $this->project->fresh()->project_leader_id);
    }
}
