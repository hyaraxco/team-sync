<?php

namespace Tests\Feature\Project;

use App\Models\JobInformation;
use App\Models\Project;
use App\Models\ProjectTask;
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

class ProjectPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scout.driver', null);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_staff_project_pages_use_current_membership_leadership_and_filters(): void
    {
        $user = User::factory()->create();
        $user->assignRole('staff');
        $profile = StaffMemberProfile::factory()->forUser($user)->create();
        $jobTeam = Team::factory()->create(['team_lead_id' => null]);
        $pivotTeam = Team::factory()->create(['team_lead_id' => null]);
        $formerTeam = Team::factory()->create(['team_lead_id' => null]);
        JobInformation::factory()->create(['staff_member_id' => $profile->id, 'team_id' => $jobTeam->id, 'status' => 'active']);
        foreach ([$pivotTeam, $formerTeam] as $team) {
            TeamMember::factory()->create([
                'team_id' => $team->id,
                'staff_member_id' => $profile->id,
                'left_at' => $team->is($formerTeam) ? now()->subDay() : null,
            ]);
        }
        $visible = [];
        foreach ([$jobTeam, $pivotTeam, $formerTeam] as $index => $team) {
            $project = Project::factory()->create([
                'name' => 'Needle '.$index, 'status' => 'active', 'project_leader_id' => null,
                'created_at' => now()->subDays($index + 1),
            ]);
            $project->teams()->attach($team->id, ['assigned_at' => now()]);
            if (! $team->is($formerTeam)) {
                $visible[] = $project->id;
            }
        }
        $led = Project::factory()->create([
            'name' => 'Needle led', 'status' => 'active', 'project_leader_id' => $profile->id,
            'created_at' => now()->subDays(5),
        ]);
        $visible[] = $led->id;
        Project::factory()->create(['name' => 'Needle draft', 'status' => 'draft', 'project_leader_id' => $profile->id]);
        Project::factory()->create(['name' => 'Other name', 'status' => 'active', 'project_leader_id' => $profile->id]);
        Sanctum::actingAs($user);

        $url = '/api/v1/projects/all/paginated?row_per_page=2&search=Needle&status=active';
        $first = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.meta.total', 3)->assertJsonPath('data.meta.per_page', 2)
            ->assertJsonPath('data.meta.last_page', 2)->assertJsonPath('data.meta.current_page', 1);
        $second = $this->getJson($url.'&page=2')->assertOk()
            ->assertJsonPath('data.meta.current_page', 2)->assertJsonCount(1, 'data.data');
        $this->assertSame($visible, array_merge(array_column($first->json('data.data'), 'id'), array_column($second->json('data.data'), 'id')));
    }

    public function test_staff_task_pagination_excludes_other_projects_but_includes_direct_assignments(): void
    {
        $user = User::factory()->create();
        $user->assignRole('staff');
        $profile = StaffMemberProfile::factory()->forUser($user)->create();
        $project = Project::factory()->create(['project_leader_id' => $profile->id]);
        $other = Project::factory()->create(['project_leader_id' => null]);
        $visible = ProjectTask::factory()->count(3)->create([
            'project_id' => $project->id, 'name' => 'Needle visible', 'description' => 'Ordinary work',
            'assignee_id' => null, 'status' => 'todo', 'rejected_by' => null,
        ]);
        $visible->last()->update(['name' => 'Description-only match', 'description' => 'Needle in the description']);
        ProjectTask::factory()->create(['project_id' => $project->id, 'name' => 'Excluded by search', 'description' => 'Ordinary work', 'assignee_id' => null]);
        ProjectTask::factory()->create(['project_id' => $other->id, 'name' => 'Needle hidden', 'description' => 'Needle private work', 'assignee_id' => null]);
        $assigned = ProjectTask::factory()->create(['project_id' => $other->id, 'name' => 'Assigned task', 'description' => 'Needle assigned', 'assignee_id' => $profile->id]);
        Sanctum::actingAs($user);

        $url = '/api/v1/project-tasks/all/paginated?row_per_page=2&search=Needle&project_id='.$project->id;
        $first = $this->getJson($url)->assertOk()->assertJsonPath('data.meta.total', 3)
            ->assertJsonPath('data.meta.per_page', 2)->assertJsonPath('data.meta.last_page', 2)->assertJsonCount(2, 'data.data');
        $second = $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.meta.current_page', 2)->assertJsonCount(1, 'data.data');
        $this->assertEqualsCanonicalizing($visible->modelKeys(), array_merge(array_column($first->json('data.data'), 'id'), array_column($second->json('data.data'), 'id')));
        $assignedPage = $this->getJson('/api/v1/project-tasks/all/paginated?row_per_page=10&search=Needle&project_id='.$other->id)
            ->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->assertSame([$assigned->id], array_column($assignedPage->json('data.data'), 'id'));
        $list = $this->getJson('/api/v1/project-tasks?search=Needle&project_id='.$other->id)->assertOk();
        $this->assertSame([$assigned->id], array_column($list->json('data'), 'id'));
        $this->getJson('/api/v1/project-tasks/all/paginated?row_per_page=10&search='.urlencode("' OR 1=1 --"))
            ->assertOk()->assertJsonPath('data.meta.total', 0)->assertJsonPath('data.data', []);
    }

    public function test_task_pages_include_current_team_projects_but_not_former_team_projects(): void
    {
        $user = User::factory()->create();
        $user->assignRole('staff');
        $profile = StaffMemberProfile::factory()->forUser($user)->create();
        $jobTeam = Team::factory()->create(['team_lead_id' => null]);
        JobInformation::factory()->create(['staff_member_id' => $profile->id, 'team_id' => $jobTeam->id, 'status' => 'active']);
        $expected = [];
        foreach (['job', 'active', 'former'] as $membership) {
            $team = $membership === 'job' ? $jobTeam : Team::factory()->create(['team_lead_id' => null]);
            if ($membership !== 'job') {
                TeamMember::factory()->create([
                    'team_id' => $team->id, 'staff_member_id' => $profile->id,
                    'left_at' => $membership === 'former' ? now()->subDay() : null,
                ]);
            }
            $project = Project::factory()->create(['project_leader_id' => null]);
            $project->teams()->attach($team->id, ['assigned_at' => now()]);
            $task = ProjectTask::factory()->create(['project_id' => $project->id, 'assignee_id' => null]);
            if ($membership !== 'former') {
                $expected[] = $task->id;
            }
        }
        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/project-tasks/all/paginated?row_per_page=10')
            ->assertOk()->assertJsonPath('data.meta.total', 2);
        $this->assertEqualsCanonicalizing($expected, array_column($response->json('data.data'), 'id'));
    }

    #[DataProvider('paginationEndpoints')]
    public function test_staff_without_profile_gets_empty_pages(string $endpoint): void
    {
        ProjectTask::factory()->create(['assignee_id' => null]);
        $user = User::factory()->create();
        $user->assignRole('staff');
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/'.$endpoint.'/all/paginated?row_per_page=2')
            ->assertOk()->assertJsonPath('data.meta.total', 0)->assertJsonPath('data.data', []);
    }

    public static function paginationEndpoints(): array
    {
        return [['projects'], ['project-tasks']];
    }

    #[DataProvider('paginationEndpoints')]
    public function test_pagination_rejects_guests_missing_permissions_and_invalid_page_sizes(string $endpoint): void
    {
        $url = '/api/v1/'.$endpoint.'/all/paginated';
        $this->getJson($url.'?row_per_page=2')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($url.'?row_per_page=2')->assertForbidden();
        $manager = User::factory()->create();
        $manager->assignRole('manager');
        Sanctum::actingAs($manager);
        $this->getJson($url.'?row_per_page=invalid')->assertUnprocessable()->assertJsonValidationErrors('row_per_page');
    }

    #[DataProvider('paginationEndpoints')]
    public function test_manager_can_read_other_project_data_with_filters(string $endpoint): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('manager');
        Sanctum::actingAs($manager);
        $project = Project::factory()->create(['name' => 'Needle project', 'status' => 'active', 'project_leader_id' => null]);
        $task = ProjectTask::factory()->create(['project_id' => $project->id, 'name' => 'Needle task', 'assignee_id' => null]);
        $expectedId = $endpoint === 'projects' ? $project->id : $task->id;
        $response = $this->getJson('/api/v1/'.$endpoint.'/all/paginated?row_per_page=2&search=Needle')
            ->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->assertSame([$expectedId], array_column($response->json('data.data'), 'id'));
    }
}
