<?php

namespace Tests\Feature\Team;

use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeamPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scout.driver', null);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_manager_team_pages_filter_by_user_leader_status_department_and_search(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('manager');
        // Deliberately separate user and profile IDs: team_lead_id references users.
        StaffMemberProfile::factory()->create();
        $leader = User::factory()->create();
        $profile = StaffMemberProfile::factory()->forUser($leader)->create();
        $this->assertNotSame($leader->id, $profile->id);
        $attributes = ['name' => 'Needle team', 'team_lead_id' => $leader->id, 'status' => 'active', 'department' => 'development'];
        $expected = [];
        foreach ([1, 2, 3] as $days) {
            $expected[] = Team::factory()->create($attributes + ['created_at' => now()->subDays($days)])->id;
        }
        Team::factory()->create(array_replace($attributes, ['name' => 'Other name']));
        Team::factory()->create(array_replace($attributes, ['team_lead_id' => $manager->id]));
        Team::factory()->create(array_replace($attributes, ['status' => 'dormant']));
        Team::factory()->create(array_replace($attributes, ['department' => 'design']));
        Sanctum::actingAs($manager);

        $url = '/api/v1/teams/all/paginated?row_per_page=2&search=Needle&status=active&department=development&leader_id='.$leader->id;
        $first = $this->getJson($url)->assertOk()->assertJsonPath('data.meta.total', 3)
            ->assertJsonPath('data.meta.per_page', 2)->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonPath('data.meta.from', 1)->assertJsonPath('data.meta.to', 2);
        $second = $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.from', 3)->assertJsonPath('data.meta.to', 3)->assertJsonCount(1, 'data.data');
        $this->assertSame($expected, array_merge(array_column($first->json('data.data'), 'id'), array_column($second->json('data.data'), 'id')));
    }

    public static function invalidFilters(): array
    {
        return [
            ['row_per_page=invalid', 'row_per_page'],
            ['row_per_page=0', 'row_per_page'],
            ['', 'row_per_page'],
            ['row_per_page=2&leader_id=invalid', 'leader_id'],
            ['row_per_page=2&leader_id=999999', 'leader_id'],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_team_pagination_validates_filters(string $query, string $field): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('manager');
        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/teams/all/paginated?'.$query)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_team_pagination_denies_guest_and_staff_without_team_list_permission(): void
    {
        $this->getJson('/api/v1/teams/all/paginated?row_per_page=2')->assertUnauthorized();
        $staff = User::factory()->create();
        $staff->assignRole('staff');
        Sanctum::actingAs($staff);
        $this->getJson('/api/v1/teams/all/paginated?row_per_page=2')->assertForbidden();
    }
}
