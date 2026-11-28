<?php

namespace Tests\Feature\Attendance;

use App\Models\Attendance;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AttendanceStatisticsScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::flush();
    }

    public function test_manager_statistics_scope_every_metric_and_hr_statistics_remain_company_wide(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('manager');
        $hr = User::factory()->create();
        $hr->assignRole('hr');
        $managerTeam = Team::factory()->create(['team_lead_id' => $manager->id]);
        $otherTeam = Team::factory()->create();

        $managerStaff = StaffMemberProfile::factory()->create(['user_id' => $manager->id]);
        $teamStaff = StaffMemberProfile::factory()->create();
        $outsideStaff = StaffMemberProfile::factory()->create();
        TeamMember::factory()->create(['team_id' => $managerTeam->id, 'staff_member_id' => $teamStaff->id, 'left_at' => null]);
        TeamMember::factory()->create(['team_id' => $otherTeam->id, 'staff_member_id' => $outsideStaff->id, 'left_at' => null]);

        JobInformation::factory()->forEmployee($teamStaff)->remote()->create();
        JobInformation::factory()->forEmployee($outsideStaff)->remote()->create();

        $today = now()->toDateString();
        foreach ([$managerStaff, $teamStaff, $outsideStaff] as $profile) {
            if ($profile !== $managerStaff) {
                Attendance::factory()->create([
                    'staff_member_id' => $profile->id,
                    'date' => $today,
                    'status' => 'present',
                    'check_in' => now()->setTime(8, 0),
                ]);
            }
            LeaveRequest::factory()->create([
                'staff_member_id' => $profile->id,
                'start_date' => $today,
                'end_date' => $today,
                'status' => 'pending',
            ]);
        }

        Sanctum::actingAs($manager);
        $managerStats = $this->getJson('/api/v1/attendances/statistics')->assertOk()->json('data');
        $this->assertSame(1, $managerStats['present_today']);
        $this->assertSame(1, $managerStats['remote_today']);
        $this->assertSame(1, $managerStats['pending_requests']);
        $this->assertSame(100, $managerStats['attendance_rate']);

        Sanctum::actingAs($hr);
        $hrStats = $this->getJson('/api/v1/attendances/statistics')->assertOk()->json('data');
        $this->assertSame(2, $hrStats['present_today']);
        $this->assertSame(2, $hrStats['remote_today']);
        $this->assertSame(3, $hrStats['pending_requests']);
    }
}
