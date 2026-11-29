<?php

namespace Tests\Feature\Team;

use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectTeam;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class TeamStatisticsTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 11, 23, 10, 0, 0));
        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
        ]);
        $this->activateTestLicense();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        cache()->flush();

        $user = User::factory()->create();
        $user->assignRole(Role::findByName('hr', 'sanctum'));
        Sanctum::actingAs($user);
    }

    public function test_team_statistics_endpoints_return_real_aggregate_numbers_on_sqlite(): void
    {
        $team = Team::factory()->active()->create([
            'created_at' => '2026-11-10 09:00:00',
        ]);
        $olderTeam = Team::factory()->active()->create([
            'created_at' => '2026-10-05 09:00:00',
        ]);

        $memberThisMonth = StaffMemberProfile::factory()->create();
        $memberLastMonth = StaffMemberProfile::factory()->create();

        TeamMember::factory()->forTeam($team)->forEmployee($memberThisMonth)->create([
            'joined_at' => '2026-11-12 09:00:00',
            'left_at' => null,
        ]);
        TeamMember::factory()->forTeam($team)->forEmployee($memberLastMonth)->create([
            'joined_at' => '2026-10-12 09:00:00',
            'left_at' => null,
        ]);

        $project = Project::factory()->create(['status' => ProjectStatus::ACTIVE->value]);
        ProjectTeam::create([
            'project_id' => $project->id,
            'team_id' => $team->id,
        ]);

        ProjectTask::factory()->create([
            'project_id' => $project->id,
            'status' => TaskStatus::DONE->value,
            'created_at' => '2026-11-05 10:00:00',
            'updated_at' => '2026-11-15 10:00:00',
        ]);
        ProjectTask::factory()->create([
            'project_id' => $project->id,
            'status' => TaskStatus::TODO->value,
            'created_at' => '2026-11-06 10:00:00',
            'updated_at' => '2026-11-06 10:00:00',
        ]);

        $this->assertNotNull($olderTeam->id);

        $this->getJson('/api/v1/teams/statistics')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.added_this_month', 1)
            ->assertJsonPath('data.members', 2)
            ->assertJsonPath('data.members_change', 1);

        $this->getJson("/api/v1/teams/{$team->id}/statistics")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.active_members', 2)
            ->assertJsonPath('data.projects_assigned', 1)
            ->assertJsonPath('data.team_performance', 50)
            ->assertJsonPath('data.completion_rate', 50);

        $chartResponse = $this->getJson("/api/v1/teams/{$team->id}/chart-data")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(['Aug', 'Sep', 'Oct', 'Nov'], $chartResponse->json('data.months'));
        $this->assertSame([0, 0, 1, 1], $chartResponse->json('data.member_growth'));
        $this->assertSame([0, 0, 0, 2], $chartResponse->json('data.task_growth'));
    }
}
