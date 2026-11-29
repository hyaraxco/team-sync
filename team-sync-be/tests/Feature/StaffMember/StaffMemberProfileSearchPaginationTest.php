<?php

namespace Tests\Feature\StaffMember;

use App\Interfaces\StaffMemberProfileRepositoryInterface;
use App\Models\JobInformation;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection as BaseCollection;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;
use Tests\TestCase;

class StaffMemberProfileSearchPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_broad_match_search_is_paginated_in_created_at_desc_order_without_fetching_all_keys(): void
    {
        $engine = new RecordingStaffSearchEngine;
        config(['scout.driver' => 'staff-search-test']);
        app(EngineManager::class)->extend('staff-search-test', fn () => $engine);
        app(EngineManager::class)->forgetEngines();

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

        $engine->records = array_map(fn (StaffMemberProfile $profile) => [
            'id' => $profile->id,
            'created_at' => $profile->created_at->timestamp,
        ], $profiles);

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
        $expectedPage1 = array_slice($expectedOrder, 0, 2);
        $expectedPage2 = array_slice($expectedOrder, 2, 2);
        $expectedPage3 = array_slice($expectedOrder, 4, 1);

        $this->assertSame($expectedPage1, $firstIds);
        $this->assertSame($expectedPage2, $secondIds);
        $this->assertSame($expectedPage3, $thirdIds);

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

    public function test_filtered_search_preserves_created_at_desc_ordering_across_pages(): void
    {
        $engine = new RecordingStaffSearchEngine;
        config(['scout.driver' => 'staff-search-test']);
        app(EngineManager::class)->extend('staff-search-test', fn () => $engine);
        app(EngineManager::class)->forgetEngines();

        $profiles = [];
        $baseTime = Carbon::parse('2026-11-29 08:00:00');

        for ($i = 1; $i <= 5; $i++) {
            $user = User::factory()->create([
                'name' => 'Filter Match '.$i,
                'email' => 'filter-match-'.$i.'@example.test',
            ]);

            $profile = StaffMemberProfile::factory()->create([
                'user_id' => $user->id,
                'code' => 'FILTER-'.$i,
                'created_at' => (clone $baseTime)->addMinutes($i * 10),
                'updated_at' => (clone $baseTime)->addMinutes($i * 10),
            ]);

            // Profile 2 is 'on_leave', other profiles are 'active'
            JobInformation::factory()->create([
                'staff_member_id' => $profile->id,
                'status' => $i === 2 ? 'on_leave' : 'active',
            ]);

            $profiles[] = $profile;
        }

        $engine->records = array_map(fn (StaffMemberProfile $profile) => [
            'id' => $profile->id,
            'created_at' => $profile->created_at->timestamp,
        ], $profiles);

        $repository = app(StaffMemberProfileRepositoryInterface::class);

        Paginator::currentPageResolver(fn () => 1);
        $firstPage = $repository->getAllPaginated('filter', 'active', null, null, null, 2);

        Paginator::currentPageResolver(fn () => 2);
        $secondPage = $repository->getAllPaginated('filter', 'active', null, null, null, 2);

        $firstIds = $firstPage->getCollection()->pluck('id')->all();
        $secondIds = $secondPage->getCollection()->pluck('id')->all();

        // Active profiles in created_at DESC order: Profile 5 -> Profile 4 -> Profile 3 -> Profile 1
        $this->assertSame([$profiles[4]->id, $profiles[3]->id], $firstIds);
        $this->assertSame([$profiles[2]->id, $profiles[0]->id], $secondIds);
        $this->assertSame(4, $firstPage->total());
        $this->assertSame(2, $firstPage->lastPage());
        $this->assertSame(4, $secondPage->total());

        // Boundary check: Profile 4 (page 1 last) is strictly newer than Profile 3 (page 2 first)
        $this->assertTrue($firstPage->getCollection()->last()->created_at->gt($secondPage->getCollection()->first()->created_at));
    }
}

class RecordingStaffSearchEngine extends NullEngine
{
    /** @var array<int, array{id: int|string, created_at: int}> */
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

        foreach ($builder->orders as $order) {
            $items = $order['direction'] === 'desc'
                ? $items->sortByDesc($order['column'])
                : $items->sortBy($order['column']);
        }

        $slice = $items->forPage((int) $page, (int) $perPage)->values();

        $hits = $slice->map(fn ($item) => ['id' => $item['id']])->all();

        return [
            'hits' => $hits,
            'totalHits' => count($this->records),
            'totalPages' => (int) ceil(count($this->records) / max(1, (int) $perPage)),
        ];
    }

    public function keys(Builder $builder)
    {
        $this->keysCalls++;

        $items = collect($this->records);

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
