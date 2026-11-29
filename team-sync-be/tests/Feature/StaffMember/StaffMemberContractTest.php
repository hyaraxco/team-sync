<?php

namespace Tests\Feature\StaffMember;

use App\Models\StaffMemberProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class StaffMemberContractTest extends TestCase
{
    use ActivatesLicense;
    use RefreshDatabase;

    public function test_staff_members_endpoints_exist(): void
    {
        $this->getJson('/api/v1/staff-members')->assertStatus(401);
        $this->getJson('/api/v1/staff-members/statistics')->assertStatus(401);
    }

    public function test_staff_members_statistics_returns_real_counts_on_sqlite(): void
    {
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        $this->activateTestLicense();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        cache()->flush();

        StaffMemberProfile::factory()->count(2)->create();

        $user = User::factory()->create();
        $user->assignRole(Role::findByName('hr', 'sanctum'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/staff-members/statistics')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.added_this_month', 2);
    }
}
