<?php

namespace Tests\Feature\Cache;

use App\Constants\CacheConstants;
use App\Interfaces\AttendanceRepositoryInterface;
use App\Interfaces\DashboardRepositoryInterface;
use App\Interfaces\LeaveRequestRepositoryInterface;
use App\Interfaces\StaffMemberProfileRepositoryInterface;
use App\Models\Company;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\LeaveEntitlementSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class StatisticsCacheInvalidationTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    private DashboardRepositoryInterface $dashboardRepository;

    private AttendanceRepositoryInterface $attendanceRepository;

    private LeaveRequestRepositoryInterface $leaveRequestRepository;

    private StaffMemberProfileRepositoryInterface $staffProfileRepository;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-07-15 09:00:00');

        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
            LeaveEntitlementSeeder::class,
        ]);

        Company::query()->create([
            'name' => 'PT Test',
            'slug' => 'test',
            'domain' => 'test.local',
            'timezone' => 'Asia/Jakarta',
            'locale' => 'id',
            'currency' => 'IDR',
            'is_active' => true,
            'settings' => [],
        ]);

        $this->activateTestLicense(['attendance', 'performance']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->dashboardRepository = app(DashboardRepositoryInterface::class);
        $this->attendanceRepository = app(AttendanceRepositoryInterface::class);
        $this->leaveRequestRepository = app(LeaveRequestRepositoryInterface::class);
        $this->staffProfileRepository = app(StaffMemberProfileRepositoryInterface::class);

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_attendance_check_in_and_check_out_invalidate_statistics_caches(): void
    {
        [$staffUser, $staffProfile] = $this->createUserWithRoleAndProfile('staff', 'office');
        [$hrUser] = $this->createUserWithRoleAndProfile('hr', 'office');

        Sanctum::actingAs($hrUser);
        $this->warmCaches($staffProfile->id);

        $this->assertSame(0, $this->attendanceRepository->getStatistics()['present_today']);
        $this->assertSame(0.0, (float) $this->dashboardRepository->getStatistics()['attendance']['rate']);
        $this->assertSame(0, $this->dashboardRepository->getEmployeeStatistics($staffProfile->id)['attendance']['present_days']);

        Sanctum::actingAs($staffUser);
        $this->attendanceRepository->checkIn(['actual_work_mode' => 'office']);

        $this->assertCachesCleared($staffProfile->id);

        Sanctum::actingAs($hrUser);
        $attendanceStatsAfterCheckIn = $this->attendanceRepository->getStatistics();
        $dashboardStatsAfterCheckIn = $this->dashboardRepository->getStatistics();
        $employeeStatsAfterCheckIn = $this->dashboardRepository->getEmployeeStatistics($staffProfile->id);

        $this->assertSame(1, $attendanceStatsAfterCheckIn['present_today']);
        $this->assertGreaterThan(0.0, (float) $dashboardStatsAfterCheckIn['attendance']['rate']);
        $this->assertSame(1, $employeeStatsAfterCheckIn['attendance']['present_days']);
        $this->assertSame(0.0, (float) $employeeStatsAfterCheckIn['attendance']['total_hours']);
        $this->assertCachesWarm($staffProfile->id);

        Carbon::setTestNow('2026-07-15 09:30:00');
        Sanctum::actingAs($staffUser);
        $this->attendanceRepository->checkOut([]);

        $this->assertCachesCleared($staffProfile->id);

        Sanctum::actingAs($hrUser);
        $employeeStatsAfterCheckOut = $this->dashboardRepository->getEmployeeStatistics($staffProfile->id);
        $this->assertSame(0.5, (float) $employeeStatsAfterCheckOut['attendance']['total_hours']);
    }

    public function test_leave_request_store_and_approve_invalidate_statistics_caches(): void
    {
        [$staffUser, $staffProfile] = $this->createUserWithRoleAndProfile('staff', 'office');
        [$hrUser] = $this->createUserWithRoleAndProfile('hr', 'office');

        Sanctum::actingAs($hrUser);
        $this->warmCaches($staffProfile->id);

        $initialAttendanceStats = $this->attendanceRepository->getStatistics();
        $this->assertSame(0, $initialAttendanceStats['pending_requests']);
        $this->assertSame(0, $initialAttendanceStats['on_leave_today']);

        Sanctum::actingAs($staffUser);
        $leaveRequest = $this->leaveRequestRepository->store([
            'staff_member_id' => $staffProfile->id,
            'leave_type' => 'annual_leave',
            'start_date' => '2026-07-14',
            'end_date' => '2026-07-16',
            'reason' => 'Family matter',
        ]);

        $this->assertCachesCleared($staffProfile->id);

        Sanctum::actingAs($hrUser);
        $this->warmCaches($staffProfile->id);
        $attendanceStatsAfterStore = $this->attendanceRepository->getStatistics();
        $this->assertSame(1, $attendanceStatsAfterStore['pending_requests']);
        $this->assertSame(0, $attendanceStatsAfterStore['on_leave_today']);

        $this->leaveRequestRepository->approve((string) $leaveRequest->id);

        $this->assertCachesCleared($staffProfile->id);

        $attendanceStatsAfterApprove = $this->attendanceRepository->getStatistics();
        $this->assertSame(0, $attendanceStatsAfterApprove['pending_requests']);
        $this->assertSame(1, $attendanceStatsAfterApprove['on_leave_today']);
    }

    public function test_staff_member_create_and_update_invalidate_statistics_caches(): void
    {
        [$staffUser, $staffProfile] = $this->createUserWithRoleAndProfile('staff', 'office');
        [$hrUser] = $this->createUserWithRoleAndProfile('hr', 'office');

        Sanctum::actingAs($staffUser);
        $this->attendanceRepository->checkIn(['actual_work_mode' => 'office']);

        Sanctum::actingAs($hrUser);
        $this->warmCaches($staffProfile->id);

        $initialDashboardStats = $this->dashboardRepository->getStatistics();
        $initialAttendanceStats = $this->attendanceRepository->getStatistics();
        $this->assertSame(2, $initialDashboardStats['employees']['total']);
        $this->assertSame(0, $initialAttendanceStats['remote_today']);
        $this->assertSame(50.0, (float) $initialAttendanceStats['attendance_rate']);

        $createdEmployee = $this->staffProfileRepository->create([
            'name' => 'New Employee',
            'email' => 'new.employee@test.local',
            'password' => 'password123',
            'roles' => ['staff'],
            'identity_number' => '3201010101010099',
            'phone' => '081234567899',
            'date_of_birth' => '1995-01-15',
            'gender' => 'male',
            'place_of_birth' => 'Jakarta',
            'address' => 'Jl. Sudirman No. 1',
            'city' => 'Jakarta',
            'postal_code' => '10220',
            'job_title' => 'Engineer',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => 'office',
            'start_date' => '2026-07-01',
            'monthly_salary' => 10000000,
            'bank_name' => 'bca',
            'account_number' => '1234567890',
            'account_holder_name' => 'New Employee',
            'emergency_contacts' => [
                [
                    'full_name' => 'Emergency Contact',
                    'relationship' => 'Sibling',
                    'phone' => '081234567800',
                    'email' => 'emergency@test.local',
                ],
            ],
        ]);

        $this->assertGlobalCachesCleared();

        $dashboardStatsAfterCreate = $this->dashboardRepository->getStatistics();
        $attendanceStatsAfterCreate = $this->attendanceRepository->getStatistics();
        $this->assertSame(3, $dashboardStatsAfterCreate['employees']['total']);
        $this->assertSame(33.3, (float) $attendanceStatsAfterCreate['attendance_rate']);

        $this->warmCaches($staffProfile->id);

        $this->staffProfileRepository->update((string) $staffProfile->id, [
            'work_location' => 'remote',
        ]);

        $this->assertCachesCleared($staffProfile->id);

        $attendanceStatsAfterUpdate = $this->attendanceRepository->getStatistics();
        $this->assertSame(1, $attendanceStatsAfterUpdate['remote_today']);
        $this->assertNotNull($createdEmployee->id);
    }

    private function warmCaches(int $employeeId): void
    {
        $this->dashboardRepository->getStatistics();
        $this->dashboardRepository->getEmployeeStatistics($employeeId);
        $this->attendanceRepository->getStatistics();

        $this->assertCachesWarm($employeeId);
    }

    private function assertCachesWarm(int $employeeId): void
    {
        $hourKey = now()->format('Y-m-d-H');

        $this->assertTrue(Cache::has(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.$hourKey));
        $this->assertTrue(Cache::has(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'employee_'.$employeeId.'_'.$hourKey));
        $this->assertTrue(Cache::has(CacheConstants::CACHE_KEY_ATTENDANCE_STATISTICS.$hourKey));
    }

    private function assertCachesCleared(int $employeeId): void
    {
        $hourKey = now()->format('Y-m-d-H');

        $this->assertFalse(Cache::has(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.$hourKey));
        $this->assertFalse(Cache::has(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.'employee_'.$employeeId.'_'.$hourKey));
        $this->assertFalse(Cache::has(CacheConstants::CACHE_KEY_ATTENDANCE_STATISTICS.$hourKey));
    }

    private function assertGlobalCachesCleared(): void
    {
        $hourKey = now()->format('Y-m-d-H');

        $this->assertFalse(Cache::has(CacheConstants::CACHE_KEY_DASHBOARD_STATISTICS.$hourKey));
        $this->assertFalse(Cache::has(CacheConstants::CACHE_KEY_ATTENDANCE_STATISTICS.$hourKey));
    }

    /**
     * @return array{0: User, 1: StaffMemberProfile}
     */
    private function createUserWithRoleAndProfile(string $role, string $workLocation): array
    {
        $profile = StaffMemberProfile::withoutSyncingToSearch(function () {
            return StaffMemberProfile::factory()->create();
        });

        $profile->jobInformation()->create([
            'staff_member_id' => $profile->id,
            'job_title' => 'Staff Member',
            'status' => 'active',
            'employment_type' => 'full_time',
            'work_location' => $workLocation,
            'start_date' => '2025-01-01',
            'monthly_salary' => 10000000,
        ]);

        $user = User::query()->findOrFail($profile->user_id);
        $user->assignRole(Role::findByName($role, 'sanctum'));

        return [$user, $profile];
    }
}
