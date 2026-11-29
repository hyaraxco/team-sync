<?php

namespace Tests\Feature\StaffMember;

use App\Interfaces\ProjectRepositoryInterface;
use App\Models\JobInformation;
use App\Models\Project;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\ProjectMembershipService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffMemberProjectIndexInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private RecordingIndexEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'sanctum']);

        $this->engine = new RecordingIndexEngine;
        config(['scout.driver' => 'invalidation-test']);
        app(EngineManager::class)->extend('invalidation-test', fn () => $this->engine);
        app(EngineManager::class)->forgetEngines();
    }

    public function test_assign_teams_attach_and_detach_updates_team_member_project_ids(): void
    {
        $projectRepository = app(ProjectRepositoryInterface::class);

        $team1 = Team::factory()->create();
        $team2 = Team::factory()->create();

        $user1 = User::factory()->create();
        $profile1 = StaffMemberProfile::factory()->create(['user_id' => $user1->id]);
        TeamMember::factory()->create([
            'team_id' => $team1->id,
            'staff_member_id' => $profile1->id,
            'left_at' => null,
        ]);

        $user2 = User::factory()->create();
        $profile2 = StaffMemberProfile::factory()->create(['user_id' => $user2->id]);
        TeamMember::factory()->create([
            'team_id' => $team2->id,
            'staff_member_id' => $profile2->id,
            'left_at' => null,
        ]);

        $project = Project::factory()->create(['project_leader_id' => null]);

        $this->engine->updatedModels = [];

        // Attach team1 to project
        $projectRepository->update((string) $project->id, [
            'name' => $project->name,
            'teams' => [$team1->id],
        ]);

        $updatedIds = collect($this->engine->updatedModels)->pluck('id')->all();
        $this->assertContains($profile1->id, $updatedIds);

        $searchable1 = $profile1->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $this->assertContains((int) $project->id, $searchable1['project_ids']);

        $this->engine->updatedModels = [];

        // Detach team1, attach team2
        $projectRepository->update((string) $project->id, [
            'name' => $project->name,
            'teams' => [$team2->id],
        ]);

        $updatedIds2 = collect($this->engine->updatedModels)->pluck('id')->all();
        $this->assertContains($profile1->id, $updatedIds2);
        $this->assertContains($profile2->id, $updatedIds2);

        $searchable1After = $profile1->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $searchable2After = $profile2->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();

        $this->assertNotContains((int) $project->id, $searchable1After['project_ids']);
        $this->assertContains((int) $project->id, $searchable2After['project_ids']);
    }

    public function test_reassign_leader_invalidates_both_old_and_new_leader(): void
    {
        $membershipService = app(ProjectMembershipService::class);

        $team = Team::factory()->create();

        $userA = User::factory()->create();
        $profileA = StaffMemberProfile::factory()->create(['user_id' => $userA->id]);
        JobInformation::factory()->create(['staff_member_id' => $profileA->id, 'status' => 'active']);

        $userB = User::factory()->create();
        $profileB = StaffMemberProfile::factory()->create(['user_id' => $userB->id]);
        JobInformation::factory()->create(['staff_member_id' => $profileB->id, 'status' => 'active']);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $profileB->id,
            'left_at' => null,
        ]);

        $project = Project::factory()->create(['project_leader_id' => $profileA->id]);
        $project->teams()->attach($team->id, ['assigned_at' => now()]);

        $this->engine->updatedModels = [];

        $membershipService->reassignLeader($project->id, $profileB->id);

        $updatedIds = collect($this->engine->updatedModels)->pluck('id')->all();
        $this->assertContains($profileA->id, $updatedIds);
        $this->assertContains($profileB->id, $updatedIds);

        $searchableA = $profileA->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $searchableB = $profileB->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();

        $this->assertNotContains((int) $project->id, $searchableA['project_ids']);
        $this->assertContains((int) $project->id, $searchableB['project_ids']);

        // Assert that partial update during leader reassignment leaves assigned teams intact
        $freshProject = $project->fresh(['teams']);
        $this->assertEquals([$team->id], $freshProject->teams->pluck('id')->all());
    }

    public function test_create_and_delete_project_invalidates_leader_and_team_members(): void
    {
        $projectRepository = app(ProjectRepositoryInterface::class);

        $team = Team::factory()->create();

        $leaderUser = User::factory()->create();
        $leader = StaffMemberProfile::factory()->create(['user_id' => $leaderUser->id]);

        $memberUser = User::factory()->create();
        $member = StaffMemberProfile::factory()->create(['user_id' => $memberUser->id]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $member->id,
            'left_at' => null,
        ]);

        $this->engine->updatedModels = [];

        $project = $projectRepository->create([
            'name' => 'Invalidation Project',
            'type' => 'internal',
            'status' => 'active',
            'priority' => 'medium',
            'start_date' => now()->toDateString(),
            'project_leader_id' => $leader->id,
            'teams' => [$team->id],
        ]);

        $createdUpdatedIds = collect($this->engine->updatedModels)->pluck('id')->all();
        $this->assertContains($leader->id, $createdUpdatedIds);
        $this->assertContains($member->id, $createdUpdatedIds);

        $searchableLeader = $leader->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $searchableMember = $member->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $this->assertContains((int) $project->id, $searchableLeader['project_ids']);
        $this->assertContains((int) $project->id, $searchableMember['project_ids']);

        $this->engine->updatedModels = [];

        $projectRepository->delete((string) $project->id);

        $deletedUpdatedIds = collect($this->engine->updatedModels)->pluck('id')->all();
        $this->assertContains($leader->id, $deletedUpdatedIds);
        $this->assertContains($member->id, $deletedUpdatedIds);

        $searchableLeaderAfter = $leader->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $searchableMemberAfter = $member->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray();
        $this->assertNotContains((int) $project->id, $searchableLeaderAfter['project_ids']);
        $this->assertNotContains((int) $project->id, $searchableMemberAfter['project_ids']);
    }

    public function test_transaction_rollback_does_not_publish_to_scout(): void
    {
        $projectRepository = app(ProjectRepositoryInterface::class);
        $team = Team::factory()->create();

        $this->engine->updatedModels = [];

        try {
            DB::transaction(function () use ($projectRepository, $team) {
                $projectRepository->create([
                    'name' => 'Failing Project',
                    'type' => 'internal',
                    'status' => 'active',
                    'priority' => 'medium',
                    'start_date' => now()->toDateString(),
                    'teams' => [$team->id],
                ]);

                throw new \RuntimeException('Intentional rollback');
            });
        } catch (\RuntimeException $e) {
            // caught
        }

        $this->assertEmpty($this->engine->updatedModels);
    }

    public function test_child_mutation_rollback_does_not_publish_to_scout(): void
    {
        $user = User::factory()->create();
        $profile = StaffMemberProfile::factory()->create(['user_id' => $user->id]);
        $jobInfo = JobInformation::factory()->create([
            'staff_member_id' => $profile->id,
            'status' => 'active',
        ]);

        $this->engine->updatedModels = [];

        try {
            DB::transaction(function () use ($jobInfo) {
                // Mutating JobInformation touches parent StaffMemberProfile
                $jobInfo->update(['status' => 'resigned']);

                throw new \RuntimeException('Intentional child rollback');
            });
        } catch (\RuntimeException $e) {
            // caught
        }

        // Scout after_commit must discard the uncommitted update
        $this->assertEmpty($this->engine->updatedModels);

        $freshProfile = $profile->fresh(['jobInformation']);
        $this->assertSame('active', $freshProfile->jobInformation->status);
        $this->assertSame('active', $freshProfile->toSearchableArray()['status']);
    }
}

class RecordingIndexEngine extends NullEngine
{
    /** @var array<int, Model> */
    public array $updatedModels = [];

    public function update($models)
    {
        foreach ($models as $model) {
            $this->updatedModels[] = $model;
        }
    }
}
