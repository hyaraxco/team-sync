<?php

namespace Tests\Feature\Attendance;

use App\Models\HybridScheduleOverride;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class HybridScheduleOverrideDecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private StaffMemberProfile $inTeam;

    private StaffMemberProfile $outsideTeam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->manager = User::factory()->create();
        $this->manager->assignRole('manager');
        $team = Team::factory()->create(['team_lead_id' => $this->manager->id]);
        $this->inTeam = StaffMemberProfile::factory()->create();
        $this->outsideTeam = StaffMemberProfile::factory()->create();
        TeamMember::factory()->create([
            'team_id' => $team->id,
            'staff_member_id' => $this->inTeam->id,
            'left_at' => null,
        ]);
    }

    public function test_manager_can_decide_led_team_override_but_cannot_decide_outside_team_override(): void
    {
        $inTeamOverride = HybridScheduleOverride::factory()->create([
            'staff_member_id' => $this->inTeam->id,
            'status' => 'pending',
        ]);
        $outsideOverride = HybridScheduleOverride::factory()->create([
            'staff_member_id' => $this->outsideTeam->id,
            'status' => 'pending',
        ]);
        Sanctum::actingAs($this->manager);

        $this->postJson("/api/v1/hybrid-schedule-overrides/{$inTeamOverride->id}/approve")->assertOk();
        $this->postJson("/api/v1/hybrid-schedule-overrides/{$outsideOverride->id}/reject", [
            'review_notes' => 'Out of scope rejection reason.',
        ])->assertForbidden();

        $this->assertDatabaseHas('hybrid_schedule_overrides', [
            'id' => $inTeamOverride->id,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('hybrid_schedule_overrides', [
            'id' => $outsideOverride->id,
            'status' => 'pending',
            'review_notes' => null,
        ]);
    }

    public function test_decided_override_cannot_be_decided_again(): void
    {
        $override = HybridScheduleOverride::factory()->create([
            'staff_member_id' => $this->inTeam->id,
            'status' => 'pending',
        ]);
        Sanctum::actingAs($this->manager);

        $this->postJson("/api/v1/hybrid-schedule-overrides/{$override->id}/approve")->assertOk();
        $this->postJson("/api/v1/hybrid-schedule-overrides/{$override->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Hanya permintaan dengan status pending yang dapat disetujui.');
    }
}
