<?php

namespace Tests\Feature\StaffMember;

use App\Interfaces\StaffMemberProfileRepositoryInterface;
use App\Models\JobInformation;
use App\Models\Project;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection as BaseCollection;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffMemberProfileSearchPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'sanctum']);
    }

    private function setupTestEngine(): RecordingStaffSearchEngine
    {
        $engine = new RecordingStaffSearchEngine;
        config(['scout.driver' => 'staff-search-test']);
        app(EngineManager::class)->extend('staff-search-test', fn () => $engine);
        app(EngineManager::class)->forgetEngines();

        return $engine;
    }

    public function test_broad_match_search_is_paginated_in_created_at_desc_order_without_fetching_all_keys(): void
    {
        $engine = $this->setupTestEngine();

        $profiles = [];
        $baseTime = Carbon::parse('2026-11-29 10:00:00');

        for ($i = 1; $i <= 5; $i++) {
            $user = User::factory()->create([
                'name' => 'Broad Match '.$i,
                'email' => 'broad-match-'.$i.'@example.test',
            ]);

            $profiles[] = StaffMemberProfile::factory()->create([
                'user_id' => $user->id,
                'code' => 'BROAD-'.$i,
                'created_at' => (clone $baseTime)->addMinutes($i * 10),
                'updated_at' => (clone $baseTime)->addMinutes($i * 10),
            ]);
        }

        $engine->records = array_map(fn (StaffMemberProfile $profile) => $profile->toSearchableArray(), $profiles);

        $repository = app(StaffMemberProfileRepositoryInterface::class);

        Paginator::currentPageResolver(fn () => 1);
        $firstPage = $repository->getAllPaginated('broad', null, null, null, null, 2);

        Paginator::currentPageResolver(fn () => 2);
        $secondPage = $repository->getAllPaginated('broad', null, null, null, null, 2);

        Paginator::currentPageResolver(fn () => 3);
        $thirdPage = $repository->getAllPaginated('broad', null, null, null, null, 2);

        $firstIds = $firstPage->getCollection()->pluck('id')->all();
        $secondIds = $secondPage->getCollection()->pluck('id')->all();
        $thirdIds = $thirdPage->getCollection()->pluck('id')->all();

        // Exact expected IDs in created_at DESC order:
        // Profile 5 (latest) -> Profile 4 -> Profile 3 -> Profile 2 -> Profile 1 (oldest)
        $expectedOrder = array_reverse(array_map(fn (StaffMemberProfile $profile) => $profile->id, $profiles));
        $this->assertSame(array_slice($expectedOrder, 0, 2), $firstIds);
        $this->assertSame(array_slice($expectedOrder, 2, 2), $secondIds);
        $this->assertSame(array_slice($expectedOrder, 4, 1), $thirdIds);

        // Assert strictly descending created_at timestamps across page boundaries
        $this->assertTrue($firstPage->getCollection()->first()->created_at->gt($firstPage->getCollection()->last()->created_at));
        $this->assertTrue($firstPage->getCollection()->last()->created_at->gt($secondPage->getCollection()->first()->created_at));
        $this->assertTrue($secondPage->getCollection()->first()->created_at->gt($secondPage->getCollection()->last()->created_at));
        $this->assertTrue($secondPage->getCollection()->last()->created_at->gt($thirdPage->getCollection()->first()->created_at));

        $this->assertSame(2, $firstPage->perPage());
        $this->assertSame(2, $firstPage->count());
        $this->assertSame(1, $firstPage->currentPage());
        $this->assertSame(5, $firstPage->total());
        $this->assertSame(3, $firstPage->lastPage());
        $this->assertSame(2, $secondPage->currentPage());
        $this->assertSame(2, $secondPage->count());
        $this->assertSame(5, $secondPage->total());
        $this->assertSame(3, $thirdPage->currentPage());
        $this->assertSame(1, $thirdPage->count());
        $this->assertSame(5, $thirdPage->total());

        // Bounded retrieval check: paginate called 3 times, keys() never called
        $this->assertSame(3, $engine->paginateCalls);
        $this->assertSame(0, $engine->keysCalls);
        $this->assertSame(2, $engine->lastPerPage);
        $this->assertSame(3, $engine->lastPage);
        $this->assertSame([['column' => 'created_at', 'direction' => 'desc']], $engine->lastOrders);
    }

    public function test_filtered_search_by_status_preserves_created_at_desc_ordering_without_fetching_keys(): void
    {
        $engine = $this->setupTestEngine();

        $profiles = [];
        $baseTime = Carbon::parse('2026-11-29 08:00:00');

        for ($i = 1; $i <= 5; $i++) {
            $user = User::factory()->create([
                'name' => 'Status Match '.$i,
                'email' => 'status-match-'.$i.'@example.test',
            ]);

            $profile = StaffMemberProfile::factory()->create([
                'user_id' => $user->id,
                'code' => 'STATUS-'.$i,
                'created_at' => (clone $baseTime)->addMinutes($i * 10),
                'updated_at' => (clone $baseTime)->addMinutes($i * 10),
            ]);

            JobInformation::factory()->create([
                'staff_member_id' => $profile->id,
                'status' => $i === 2 ? 'on_leave' : 'active',
            ]);

            $profiles[] = $profile->fresh(['jobInformation']);
        }

        $engine->records = array_map(fn (StaffMemberProfile $p) => $p->toSearchableArray(), $profiles);

        $repository = app(StaffMemberProfileRepositoryInterface::class);

        Paginator::currentPageResolver(fn () => 1);
        $firstPage = $repository->getAllPaginated('status', 'active', null, null, null, 2);

        Paginator::currentPageResolver(fn () => 2);
        $secondPage = $repository->getAllPaginated('status', 'active', null, null, null, 2);

        $firstIds = $firstPage->getCollection()->pluck('id')->all();
        $secondIds = $secondPage->getCollection()->pluck('id')->all();

        // Active profiles in created_at DESC order: Profile 5 -> Profile 4 -> Profile 3 -> Profile 1
        $this->assertSame([$profiles[4]->id, $profiles[3]->id], $firstIds);
        $this->assertSame([$profiles[2]->id, $profiles[0]->id], $secondIds);
        $this->assertSame(4, $firstPage->total());
        $this->assertSame(2, $firstPage->lastPage());
        $this->assertSame(4, $secondPage->total());

        // Boundary check: Profile 4 is strictly newer than Profile 3
        $this->assertTrue($firstPage->getCollection()->last()->created_at->gt($secondPage->getCollection()->first()->created_at));

        // Paged retrieval check: no keys() materialization
        $this->assertSame(2, $engine->paginateCalls);
        $this->assertSame(0, $engine->keysCalls);
    }

    public function test_filtered_search_by_employment_type_and_work_location_preserves_ordering(): void
    {
        $engine = $this->setupTestEngine();

        $profiles = [];
        $baseTime = Carbon::parse('2026-11-29 07:00:00');

        for ($i = 1; $i <= 5; $i++) {
            $user = User::factory()->create([
                'name' => 'Type Match '.$i,
                'email' => 'type-match-'.$i.'@example.test',
            ]);

            $profile = StaffMemberProfile::factory()->create([
                'user_id' => $user->id,
                'code' => 'TYPE-'.$i,
                'created_at' => (clone $baseTime)->addMinutes($i * 10),
                'updated_at' => (clone $baseTime)->addMinutes($i * 10),
            ]);

            JobInformation::factory()->create([
                'staff_member_id' => $profile->id,
                'employment_type' => $i === 1 ? 'contract' : 'full_time',
                'work_location' => $i === 2 ? 'remote' : 'office',
            ]);

            $profiles[] = $profile->fresh(['jobInformation']);
        }

        $engine->records = array_map(fn (StaffMemberProfile $p) => $p->toSearchableArray(), $profiles);

        $repository = app(StaffMemberProfileRepositoryInterface::class);

        // Filter by employment_type = full_time and work_location = office
        // Profiles 5, 4, 3 match (Profile 2 has remote, Profile 1 has contract)
        Paginator::currentPageResolver(fn () => 1);
        $firstPage = $repository->getAllPaginated('type', null, 'full_time', 'office', null, 2);

        Paginator::currentPageResolver(fn () => 2);
        $secondPage = $repository->getAllPaginated('type', null, 'full_time', 'office', null, 2);

        $firstIds = $firstPage->getCollection()->pluck('id')->all();
        $secondIds = $secondPage->getCollection()->pluck('id')->all();

        $this->assertSame([$profiles[4]->id, $profiles[3]->id], $firstIds);
        $this->assertSame([$profiles[2]->id], $secondIds);
        $this->assertSame(3, $firstPage->total());
        $this->assertSame(2, $firstPage->lastPage());

        $this->assertTrue($firstPage->getCollection()->last()->created_at->gt($secondPage->getCollection()->first()->created_at));
        $this->assertSame(2, $engine->paginateCalls);
        $this->assertSame(0, $engine->keysCalls);
    }

    public function test_filtered_search_by_project_id_matches_leader_and_team_members(): void
    {
        $engine = $this->setupTestEngine();

        $project = Project::factory()->create();
        $otherProject = Project::factory()->create();
        $team = Team::factory()->create();
        $project->teams()->attach($team->id, ['assigned_at' => now()]);

        $baseTime = Carbon::parse('2026-11-29 06:00:00');
        $profiles = [];

        // Profile 1: Leader of $project (created at base + 10m)
        $user1 = User::factory()->create(['name' => 'Proj Leader']);
        $p1 = StaffMemberProfile::factory()->create([
            'user_id' => $user1->id,
            'code' => 'PROJ-1',
            'created_at' => (clone $baseTime)->addMinutes(10),
        ]);
        $project->update(['project_leader_id' => $p1->id]);
        $profiles[] = $p1;

        // Profile 2: Active member of team attached to $project (created at base + 20m)
        $user2 = User::factory()->create(['name' => 'Team Active']);
        $p2 = StaffMemberProfile::factory()->create([
            'user_id' => $user2->id,
            'code' => 'PROJ-2',
            'created_at' => (clone $baseTime)->addMinutes(20),
        ]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $p2->id,
            'left_at' => null,
        ]);
        $profiles[] = $p2;

        // Profile 3: Left team of $project (should not match, created at base + 30m)
        $user3 = User::factory()->create(['name' => 'Team Departed']);
        $p3 = StaffMemberProfile::factory()->create([
            'user_id' => $user3->id,
            'code' => 'PROJ-3',
            'created_at' => (clone $baseTime)->addMinutes(30),
        ]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $p3->id,
            'left_at' => now()->subDay(),
        ]);
        $profiles[] = $p3;

        // Profile 4: Leader of $otherProject (created at base + 40m)
        $user4 = User::factory()->create(['name' => 'Other Leader']);
        $p4 = StaffMemberProfile::factory()->create([
            'user_id' => $user4->id,
            'code' => 'PROJ-4',
            'created_at' => (clone $baseTime)->addMinutes(40),
        ]);
        $otherProject->update(['project_leader_id' => $p4->id]);
        $profiles[] = $p4;

        // Profile 5: Second active member of team attached to $project (created at base + 50m)
        $user5 = User::factory()->create(['name' => 'Team Active 2']);
        $p5 = StaffMemberProfile::factory()->create([
            'user_id' => $user5->id,
            'code' => 'PROJ-5',
            'created_at' => (clone $baseTime)->addMinutes(50),
        ]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $p5->id,
            'left_at' => null,
        ]);
        $profiles[] = $p5;

        $engine->records = array_map(fn (StaffMemberProfile $p) => $p->fresh(['ledProjects', 'teamMembers.team.projects'])->toSearchableArray(), $profiles);

        $repository = app(StaffMemberProfileRepositoryInterface::class);

        // Matching $project: Profile 5 (newest, team), Profile 2 (team), Profile 1 (leader)
        Paginator::currentPageResolver(fn () => 1);
        $firstPage = $repository->getAllPaginated('proj', null, null, null, (string) $project->id, 2);

        Paginator::currentPageResolver(fn () => 2);
        $secondPage = $repository->getAllPaginated('proj', null, null, null, (string) $project->id, 2);

        $firstIds = $firstPage->getCollection()->pluck('id')->all();
        $secondIds = $secondPage->getCollection()->pluck('id')->all();

        $this->assertSame([$p5->id, $p2->id], $firstIds);
        $this->assertSame([$p1->id], $secondIds);
        $this->assertSame(3, $firstPage->total());
        $this->assertSame(2, $firstPage->lastPage());

        $this->assertTrue($firstPage->getCollection()->last()->created_at->gt($secondPage->getCollection()->first()->created_at));
        $this->assertSame(2, $engine->paginateCalls);
        $this->assertSame(0, $engine->keysCalls);
    }
}

class RecordingStaffSearchEngine extends NullEngine
{
    /** @var array<int, array<string, mixed>> */
    public array $records = [];

    public int $paginateCalls = 0;

    public int $keysCalls = 0;

    public int $lastPerPage = 0;

    public int $lastPage = 0;

    public array $lastOrders = [];

    public function paginate(Builder $builder, $perPage, $page)
    {
        $this->paginateCalls++;
        $this->lastPerPage = (int) $perPage;
        $this->lastPage = (int) $page;
        $this->lastOrders = $builder->orders;

        $items = collect($this->records);

        foreach ($builder->wheres as $key => $value) {
            $items = $items->filter(function ($record) use ($key, $value) {
                $recordValue = $record[$key] ?? null;
                if (is_array($recordValue)) {
                    return in_array($value, $recordValue);
                }

                return $recordValue == $value;
            });
        }

        foreach ($builder->orders as $order) {
            $items = $order['direction'] === 'desc'
                ? $items->sortByDesc($order['column'])
                : $items->sortBy($order['column']);
        }

        $slice = $items->forPage((int) $page, (int) $perPage)->values();

        $hits = $slice->map(fn ($item) => ['id' => $item['id']])->all();

        return [
            'hits' => $hits,
            'totalHits' => count($items),
            'totalPages' => (int) ceil(count($items) / max(1, (int) $perPage)),
        ];
    }

    public function keys(Builder $builder)
    {
        $this->keysCalls++;

        $items = collect($this->records);

        foreach ($builder->wheres as $key => $value) {
            $items = $items->filter(function ($record) use ($key, $value) {
                $recordValue = $record[$key] ?? null;
                if (is_array($recordValue)) {
                    return in_array($value, $recordValue);
                }

                return $recordValue == $value;
            });
        }

        foreach ($builder->orders as $order) {
            $items = $order['direction'] === 'desc'
                ? $items->sortByDesc($order['column'])
                : $items->sortBy($order['column']);
        }

        return $items->pluck('id')->values();
    }

    public function map(Builder $builder, $results, $model)
    {
        $ids = collect($results['hits'] ?? [])->pluck('id')->values()->all();

        // Deliberately return rows from DB without sorting by hit order to test restoration
        return $model->queryScoutModelsByIds($builder, $ids)->get();
    }

    public function mapIds($results)
    {
        return BaseCollection::make($results['hits'] ?? [])->pluck('id')->values();
    }

    public function getTotalCount($results)
    {
        return (int) ($results['totalHits'] ?? 0);
    }
}
