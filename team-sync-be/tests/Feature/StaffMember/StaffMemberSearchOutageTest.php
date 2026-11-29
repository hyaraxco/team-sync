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
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class StaffMemberSearchOutageTest extends TestCase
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

    private function setupOutageEngine(): FailingStaffSearchEngine
    {
        $engine = new FailingStaffSearchEngine;
        config(['scout.driver' => 'staff-search-outage-test']);
        app(EngineManager::class)->extend('staff-search-outage-test', fn () => $engine);
        app(EngineManager::class)->forgetEngines();

        return $engine;
    }

    private function actingAsHr(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName('hr', 'sanctum'));
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_directory_endpoints_fall_back_gracefully_when_scout_fails(): void
    {
        $this->actingAsHr();

        $aliceUser = User::factory()->create([
            'name' => 'Alice Outage',
            'email' => 'alice.outage@example.test',
        ]);
        $alice = StaffMemberProfile::factory()->create([
            'user_id' => $aliceUser->id,
            'code' => 'EMP-ALICE-01',
            'created_at' => Carbon::parse('2026-11-29 10:00:00'),
        ]);

        $bobUser = User::factory()->create([
            'name' => 'Bob Builder',
            'email' => 'bob.search@example.test',
        ]);
        $bob = StaffMemberProfile::factory()->create([
            'user_id' => $bobUser->id,
            'code' => 'EMP-BOB-02',
            'created_at' => Carbon::parse('2026-11-29 11:00:00'),
        ]);

        $charlieUser = User::factory()->create([
            'name' => 'Charlie Gamma',
            'email' => 'charlie@example.test',
        ]);
        $charlie = StaffMemberProfile::factory()->create([
            'user_id' => $charlieUser->id,
            'code' => 'EMP-OUTAGE-03',
            'created_at' => Carbon::parse('2026-11-29 12:00:00'),
        ]);

        $engine = $this->setupOutageEngine();
        Log::spy();

        $indexResponse = $this->getJson('/api/v1/staff-members?search=Outage');
        $indexResponse->assertOk()
            ->assertJsonPath('success', true);

        $indexIds = collect($indexResponse->json('data'))->pluck('id')->all();
        $this->assertSame([$charlie->id, $alice->id], $indexIds);
        $this->assertNotContains($bob->id, $indexIds);

        $paginatedResponse = $this->getJson('/api/v1/staff-members/all/paginated?search=Outage&row_per_page=10');
        $paginatedResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.meta.total', 2);

        $paginatedIds = collect($paginatedResponse->json('data.data'))->pluck('id')->all();
        $this->assertSame([$charlie->id, $alice->id], $paginatedIds);
        $this->assertNotContains($bob->id, $paginatedIds);

        $this->assertSame(1, $engine->keysCalls);
        $this->assertSame(1, $engine->paginateCalls);

        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_repository_get_all_and_get_all_paginated_apply_filters_and_exclude_pii_during_outage(): void
    {
        $project = Project::factory()->create();
        $team = Team::factory()->create();
        $project->teams()->attach($team->id, ['assigned_at' => now()]);

        $user1 = User::factory()->create([
            'name' => 'Delta Search One',
            'email' => 'delta1@example.test',
        ]);
        $p1 = StaffMemberProfile::factory()->create([
            'user_id' => $user1->id,
            'code' => 'DELTA-01',
            'phone' => '081234567890',
            'identity_number' => '3201010101010001',
            'created_at' => Carbon::parse('2026-11-29 08:00:00'),
        ]);
        JobInformation::factory()->create([
            'staff_member_id' => $p1->id,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
        ]);
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $p1->id,
            'left_at' => null,
        ]);

        $user2 = User::factory()->create([
            'name' => 'Delta Search Two',
            'email' => 'delta2@example.test',
        ]);
        $p2 = StaffMemberProfile::factory()->create([
            'user_id' => $user2->id,
            'code' => 'DELTA-02',
            'phone' => '089876543210',
            'identity_number' => '3201010101010002',
            'created_at' => Carbon::parse('2026-11-29 09:00:00'),
        ]);
        JobInformation::factory()->create([
            'staff_member_id' => $p2->id,
            'status' => 'on_leave',
            'employment_type' => 'contract',
            'work_location' => 'remote',
        ]);

        $user3 = User::factory()->create([
            'name' => 'Delta Search Three',
            'email' => 'delta3@example.test',
        ]);
        $p3 = StaffMemberProfile::factory()->create([
            'user_id' => $user3->id,
            'code' => 'DELTA-03',
            'phone' => '085555555555',
            'identity_number' => '3201010101010003',
            'created_at' => Carbon::parse('2026-11-29 10:00:00'),
        ]);
        JobInformation::factory()->create([
            'staff_member_id' => $p3->id,
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
        ]);
        $project->update(['project_leader_id' => $p3->id]);

        $this->setupOutageEngine();
        Log::spy();

        $repository = app(StaffMemberProfileRepositoryInterface::class);

        $allResults = $repository->getAll('delta', 'active', 'full_time', 'office', (string) $project->id, null, true);
        $this->assertSame([$p3->id, $p1->id], $allResults->pluck('id')->all());

        $paginatedResults = $repository->getAllPaginated('delta', 'active', 'full_time', 'office', (string) $project->id, 10);
        $this->assertSame([$p3->id, $p1->id], $paginatedResults->getCollection()->pluck('id')->all());

        // Fallback must never search PII fields such as phone or identity_number
        $this->assertCount(0, $repository->getAll('081234567890', null, null, null, null, null, true));
        $this->assertCount(0, $repository->getAll('3201010101010001', null, null, null, null, null, true));
        $this->assertSame(0, $repository->getAllPaginated('081234567890', null, null, null, null, 10)->total());
        $this->assertSame(0, $repository->getAllPaginated('3201010101010001', null, null, null, null, 10)->total());
    }

    public function test_non_search_directory_listing_never_touches_scout(): void
    {
        $this->actingAsHr();

        $user = User::factory()->create(['name' => 'No Search Staff']);
        $profile = StaffMemberProfile::factory()->create([
            'user_id' => $user->id,
            'code' => 'NOSEARCH-01',
        ]);

        $engine = $this->setupOutageEngine();

        $this->getJson('/api/v1/staff-members')
            ->assertOk()
            ->assertJsonFragment(['id' => $profile->id]);

        $this->getJson('/api/v1/staff-members/all/paginated?row_per_page=10')
            ->assertOk()
            ->assertJsonFragment(['id' => $profile->id]);

        $repository = app(StaffMemberProfileRepositoryInterface::class);
        $this->assertTrue($repository->getAll(null, null, null, null, null, null, true)->contains('id', $profile->id));
        $this->assertTrue($repository->getAllPaginated(null, null, null, null, null, 10)->getCollection()->contains('id', $profile->id));

        $this->assertSame(0, $engine->searchCalls);
        $this->assertSame(0, $engine->keysCalls);
        $this->assertSame(0, $engine->paginateCalls);
    }
}

class FailingStaffSearchEngine extends NullEngine
{
    public int $searchCalls = 0;

    public int $keysCalls = 0;

    public int $paginateCalls = 0;

    public function search(Builder $builder)
    {
        $this->searchCalls++;

        throw new \RuntimeException('Meilisearch connection refused');
    }

    public function paginate(Builder $builder, $perPage, $page)
    {
        $this->paginateCalls++;

        throw new \RuntimeException('Meilisearch connection refused');
    }

    public function keys(Builder $builder)
    {
        $this->keysCalls++;

        throw new \RuntimeException('Meilisearch connection refused');
    }
}
