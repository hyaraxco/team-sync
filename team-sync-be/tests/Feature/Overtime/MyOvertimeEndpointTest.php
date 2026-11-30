<?php

namespace Tests\Feature\Overtime;

use App\Models\OvertimeRecord;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class MyOvertimeEndpointTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->activateTestLicense(['overtime']);
    }

    public function test_overtime_lists_only_the_employees_records_and_can_filter_and_paginate_them(): void
    {
        [$employee, $otherEmployee] = StaffMemberProfile::withoutSyncingToSearch(
            fn () => StaffMemberProfile::factory()->count(2)->create()
        );

        $olderApproved = OvertimeRecord::factory()->forEmployee($employee)->approved()->create([
            'date' => '2026-01-05',
        ]);
        $newerApproved = OvertimeRecord::factory()->forEmployee($employee)->approved()->hours(2.5)->create([
            'date' => '2026-01-06',
        ]);
        $pending = OvertimeRecord::factory()->forEmployee($employee)->create([
            'date' => '2026-01-07',
        ]);
        OvertimeRecord::factory()->forEmployee($otherEmployee)->approved()->create([
            'date' => '2026-01-08',
        ]);

        Sanctum::actingAs($employee->user);

        $this->getJson('/api/v1/overtime/my-overtime')
            ->assertOk()
            ->assertJsonCount(3, 'data.data')
            ->assertJsonPath('data.data.0.id', $pending->id)
            ->assertJsonPath('data.data.1.id', $newerApproved->id)
            ->assertJsonPath('data.data.2.id', $olderApproved->id);

        $this->getJson('/api/v1/overtime/my-overtime?status=approved&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $newerApproved->id)
            ->assertJsonPath('data.data.0.staff_member_id', $employee->id)
            ->assertJsonPath('data.data.0.date', '2026-01-06')
            ->assertJsonPath('data.data.0.hours', 2.5)
            ->assertJsonPath('data.data.0.status', 'approved')
            ->assertJsonPath('data.meta.total', 2);

        $this->getJson('/api/v1/overtime/my-overtime?status=approved&per_page=1&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $olderApproved->id)
            ->assertJsonPath('data.meta.current_page', 2);
    }

    public function test_authenticated_user_without_a_staff_profile_gets_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/overtime/my-overtime')
            ->assertNotFound()
            ->assertJsonPath('message', 'Staff member profile not found');
    }

    public function test_unauthenticated_user_cannot_access_my_overtime(): void
    {
        $this->getJson('/api/v1/overtime/my-overtime')->assertUnauthorized();
    }
}
