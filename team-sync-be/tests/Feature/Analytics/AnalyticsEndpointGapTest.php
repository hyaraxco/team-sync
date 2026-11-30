<?php

namespace Tests\Feature\Analytics;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\AttendancePolicy;
use App\Models\Company;
use App\Models\HolidayCalendar;
use App\Models\JobInformation;
use App\Models\LeaveEntitlement;
use App\Models\LeaveRequest;
use App\Models\Payroll;
use App\Models\PayrollApproval;
use App\Models\PayrollApprovalPolicy;
use App\Models\PayrollDetail;
use App\Models\Project;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class AnalyticsEndpointGapTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 23)->startOfDay());

        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
        ]);

        $this->activateTestLicense();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function actingAsHr(): User
    {
        $user = User::factory()->create();
        $role = Role::findByName('hr', 'sanctum');
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    private function actingAsFinance(): User
    {
        $user = User::factory()->create();
        $role = Role::findByName('finance', 'sanctum');
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    private function assertAnalyticsRouteAccessible(string $uri, string $role = 'hr'): void
    {
        if ($role === 'finance') {
            $this->actingAsFinance();
        } else {
            $this->actingAsHr();
        }

        $this->getJson($uri)->assertOk()
            ->assertJsonStructure(['success', 'message', 'data'])
            ->assertJson(['success' => true]);
    }

    // ─── GAP-4a: Workforce Demographics ─────────────────────────────

    public function test_workforce_demographics_endpoint_exists_and_returns_data(): void
    {
        $this->actingAsHr();

        // This endpoint doesn't use MySQL-specific functions, so it should return 200
        $response = $this->getJson('/api/v1/analytics/workforce/demographics');

        $response->assertOk()
            ->assertJsonStructure(['success', 'message', 'data'])
            ->assertJson(['success' => true]);
    }

    // ─── GAP-4b: Attendance Correction Frequency ────────────────────

    public function test_attendance_correction_frequency_returns_counts_and_approval_rate(): void
    {
        $member = StaffMemberProfile::factory()->create();
        foreach (['approved', 'approved', 'rejected', 'pending'] as $index => $status) {
            $attendance = Attendance::factory()->create([
                'staff_member_id' => $member->id,
                'date' => '2026-11-'.(10 + $index),
            ]);
            AttendanceCorrection::factory()->create([
                'attendance_id' => $attendance->id,
                'staff_member_id' => $member->id,
                'status' => $status,
                'created_at' => '2026-11-23 23:59:59',
            ]);
        }
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/attendance/correction-frequency?period=1m')
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.correction_trend', [[
                'month' => 'Nov 2026', 'total' => 4, 'approved' => 2,
                'rejected' => 1, 'pending' => 1, 'approval_rate' => 50,
            ]])
            ->assertJsonPath('data.top_requesters', [[
                'employee_name' => $member->user->name,
                'employee_code' => $member->code, 'correction_count' => 4,
            ]]);
    }

    // ─── GAP-4c: Leave Approval Turnaround ──────────────────────────

    public function test_leave_approval_turnaround_returns_whole_hour_statistics(): void
    {
        $member = StaffMemberProfile::factory()->create();
        foreach (['approved' => '2026-11-10 11:59:59', 'rejected' => '2026-11-10 14:05:00', 'pending' => '2026-11-20 10:00:00'] as $status => $updatedAt) {
            LeaveRequest::factory()->create([
                'staff_member_id' => $member->id, 'status' => $status,
                'start_date' => '2026-11-15', 'end_date' => '2026-11-15', 'total_days' => 1,
                'created_at' => '2026-11-10 10:00:00', 'updated_at' => $updatedAt,
            ]);
        }
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/approval-turnaround?period=1m')
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.turnaround_by_month', [[
                'month' => 'Nov 2026', 'avg_hours' => 2.5,
                'min_hours' => 1, 'max_hours' => 4, 'total_processed' => 2,
            ]]);
    }

    public function test_leave_balance_trends_use_annual_quotas_and_approved_working_days_for_the_requested_scope(): void
    {
        $development = Team::factory()->create(['department' => 'development']);
        $sales = Team::factory()->create(['department' => 'sales']);
        [$member, $unusedQuotaMember, $outsider, $futureHire] = StaffMemberProfile::factory()->count(4)->create();
        foreach ([
            [$member, $development, '2026-01-01'],
            [$unusedQuotaMember, $development, '2025-01-01'],
            [$outsider, $sales, '2026-01-01'],
            [$futureHire, $development, '2026-12-01'],
        ] as [$employee, $team, $hiredOn]) {
            JobInformation::factory()->forEmployee($employee)->forTeam($team)->create([
                'employment_type' => 'full_time',
                'start_date' => $hiredOn,
            ]);
        }

        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'annual_leave',
            'is_eligible' => true, 'quota_scope' => 'annual', 'quota_days' => 12,
        ]);
        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'sick_leave',
            'is_eligible' => true, 'quota_scope' => 'per_occurrence', 'quota_days' => 5,
        ]);
        HolidayCalendar::factory()->create(['date' => '2026-11-02', 'applies_to' => ['full_time']]);

        foreach ([
            [$member, 'approved', '2026-09-30', '2026-10-02', 3],
            [$member, 'approved', '2026-10-30', '2026-11-03', 5],
            [$member, 'approved', '2026-11-23', '2026-11-24', 2],
            [$member, 'pending', '2026-11-05', '2026-11-06', 2],
            [$outsider, 'approved', '2026-11-09', '2026-11-10', 2],
        ] as [$employee, $status, $start, $end, $days]) {
            LeaveRequest::query()->create([
                'staff_member_id' => $employee->id, 'leave_type' => 'annual_leave', 'status' => $status,
                'start_date' => $start, 'end_date' => $end, 'total_days' => $days,
            ]);
        }
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/balance-trends?period=1m&department=development')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 24, 'used' => 6, 'remaining' => 18, 'utilization_rate' => 25,
            ]]);
        $this->getJson('/api/v1/analytics/leave/balance-trends?period=12m&department=development')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 36, 'used' => 6, 'remaining' => 30, 'utilization_rate' => 16.67,
            ]]);
        $this->getJson('/api/v1/analytics/leave/balance-trends?period=1m&department=design')
            ->assertOk()
            ->assertJsonPath('data.trends', []);
    }

    public function test_leave_balance_trends_exclude_resigned_staff_from_the_current_roster(): void
    {
        foreach (['active', 'resigned'] as $status) {
            $member = StaffMemberProfile::factory()->create();
            JobInformation::factory()->forEmployee($member)->create([
                'status' => $status, 'employment_type' => 'full_time', 'start_date' => '2026-01-01',
            ]);
            if ($status === 'resigned') {
                LeaveRequest::factory()->create([
                    'staff_member_id' => $member->id, 'leave_type' => 'annual_leave', 'status' => 'approved',
                    'start_date' => '2026-11-09', 'end_date' => '2026-11-13', 'total_days' => 5,
                ]);
            }
        }
        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'annual_leave',
            'is_eligible' => true, 'quota_scope' => 'annual', 'quota_days' => 12,
        ]);
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/balance-trends?period=1m')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 12, 'used' => 0, 'remaining' => 12, 'utilization_rate' => 0,
            ]]);
    }

    public function test_leave_balance_trends_deduct_january_usage_from_the_annual_quota_for_an_october_report(): void
    {
        $member = StaffMemberProfile::factory()->create();
        JobInformation::factory()->forEmployee($member)->active()->create([
            'employment_type' => 'full_time', 'start_date' => '2026-01-01',
        ]);
        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'annual_leave',
            'is_eligible' => true, 'quota_scope' => 'annual', 'quota_days' => 12,
        ]);
        LeaveRequest::factory()->create([
            'staff_member_id' => $member->id, 'leave_type' => 'annual_leave', 'status' => 'approved',
            'start_date' => '2026-01-05', 'end_date' => '2026-01-09', 'total_days' => 5,
        ]);
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/balance-trends?period=1m')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 12, 'used' => 5, 'remaining' => 7, 'utilization_rate' => 41.67,
            ]]);
    }

    public function test_leave_balance_trends_count_each_included_year_from_january_and_respect_employment_schedule_and_holidays(): void
    {
        $member = StaffMemberProfile::factory()->create();
        JobInformation::factory()->forEmployee($member)->active()->create([
            'employment_type' => 'full_time', 'start_date' => '2025-01-06',
        ]);
        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'annual_leave',
            'is_eligible' => true, 'quota_scope' => 'annual', 'quota_days' => 12,
        ]);
        AttendancePolicy::factory()->create([
            'employment_type' => 'full_time', 'default_working_weekdays' => ['monday', 'wednesday', 'friday'],
        ]);
        HolidayCalendar::factory()->create(['date' => '2025-01-08', 'applies_to' => null]);
        HolidayCalendar::factory()->create(['date' => '2025-01-10', 'applies_to' => ['part_time']]);
        HolidayCalendar::factory()->create(['date' => '2026-01-07', 'applies_to' => ['full_time']]);
        foreach ([
            ['2024-12-30', '2025-01-10'],
            ['2025-10-06', '2025-10-06'],
            ['2026-01-05', '2026-01-09'],
            ['2026-11-23', '2026-11-25'],
        ] as [$start, $end]) {
            LeaveRequest::factory()->create([
                'staff_member_id' => $member->id, 'leave_type' => 'annual_leave', 'status' => 'approved',
                'start_date' => $start, 'end_date' => $end, 'total_days' => 1,
            ]);
        }
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/balance-trends?period=12m')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 24, 'used' => 6, 'remaining' => 18, 'utilization_rate' => 25,
            ]]);
        $this->getJson('/api/v1/analytics/leave/balance-trends?period=ytd')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 12, 'used' => 3, 'remaining' => 9, 'utilization_rate' => 25,
            ]]);
    }

    public function test_leave_balance_trends_do_not_offset_unused_quota_with_another_employees_overage(): void
    {
        [$overQuota, $unusedQuota] = StaffMemberProfile::factory()->count(2)->create();
        foreach ([$overQuota, $unusedQuota] as $member) {
            JobInformation::factory()->forEmployee($member)->active()->create([
                'employment_type' => 'full_time', 'start_date' => '2026-01-01',
            ]);
        }
        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'annual_leave',
            'is_eligible' => true, 'quota_scope' => 'annual', 'quota_days' => 12,
        ]);
        LeaveRequest::factory()->create([
            'staff_member_id' => $overQuota->id, 'leave_type' => 'annual_leave', 'status' => 'approved',
            'start_date' => '2026-11-02', 'end_date' => '2026-11-20', 'total_days' => 15,
        ]);
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/balance-trends?period=1m')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 24, 'used' => 15, 'remaining' => 12, 'utilization_rate' => 62.5,
            ]]);
    }

    public function test_leave_balance_trends_do_not_carry_overage_into_the_next_calendar_year(): void
    {
        $member = StaffMemberProfile::factory()->create();
        JobInformation::factory()->forEmployee($member)->active()->create([
            'employment_type' => 'full_time', 'start_date' => '2025-01-01',
        ]);
        LeaveEntitlement::factory()->create([
            'employment_type' => 'full_time', 'leave_type' => 'annual_leave',
            'is_eligible' => true, 'quota_scope' => 'annual', 'quota_days' => 12,
        ]);
        LeaveRequest::factory()->create([
            'staff_member_id' => $member->id, 'leave_type' => 'annual_leave', 'status' => 'approved',
            'start_date' => '2025-12-11', 'end_date' => '2026-01-02', 'total_days' => 17,
        ]);
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/balance-trends?period=12m')
            ->assertOk()
            ->assertJsonPath('data.trends', [[
                'leave_type' => 'annual_leave', 'entitled' => 24, 'used' => 17, 'remaining' => 10, 'utilization_rate' => 70.83,
            ]]);
    }

    // ─── GAP-4d: Leave Type Distribution ────────────────────────────

    public function test_leave_type_distribution_endpoint_exists_and_returns_data(): void
    {
        $this->actingAsHr();

        // This endpoint doesn't use MySQL-specific functions, so it should return 200
        $response = $this->getJson('/api/v1/analytics/leave/type-distribution');

        $response->assertOk()
            ->assertJsonStructure(['success', 'message', 'data'])
            ->assertJson(['success' => true]);
    }

    // ─── GAP-4e: Payroll Cost Per Employee ──────────────────────────

    public function test_payroll_cost_per_employee_returns_exact_cost_and_distinct_headcount(): void
    {
        $members = StaffMemberProfile::factory()->count(3)->create();
        foreach (['2026-11-01' => 'approved', '2026-11-02' => 'paid', '2026-11-03' => 'pending'] as $date => $status) {
            $payroll = Payroll::factory()->create([
                'salary_month' => $date, 'status' => $status, 'attendance_period_id' => null,
            ]);
            foreach ($members as $index => $member) {
                $salary = $status === 'pending' ? 90000000 : ($status === 'paid' ? 1 : [3000000, 3000000, 4000001][$index]);
                PayrollDetail::create([
                    'payroll_id' => $payroll->id, 'staff_member_id' => $member->id,
                    'original_salary' => $salary, 'final_salary' => $salary,
                ]);
            }
        }
        $this->actingAsFinance();

        $this->getJson('/api/v1/analytics/payroll/cost-per-employee?period=1m')
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.cost_per_employee_trend', [[
                'month' => 'Nov 2026', 'total_cost' => 10000004,
                'employee_count' => 3, 'cost_per_employee' => 3333334.67,
            ]]);
    }

    // ─── GAP-4f: Payroll Processing Time ────────────────────────────

    public function test_payroll_processing_time_counts_each_payroll_at_its_final_approved_step(): void
    {
        $policies = [];
        foreach ([1, 2] as $order) {
            $policies[] = PayrollApprovalPolicy::create([
                'name' => 'Approval '.$order, 'min_amount' => 0,
                'required_role' => 'finance', 'approval_order' => $order,
            ]);
        }
        foreach ([
            ['2026-11-01', 'approved', '2026-11-10 11:59:59'],
            ['2026-11-02', 'paid', '2026-11-10 14:05:00'],
            ['2026-11-03', 'pending', '2026-11-20 10:00:00'],
            ['2026-11-04', 'approved', null],
            ['2026-08-01', 'approved', '2026-11-20 10:00:00'],
        ] as [$date, $status, $approvedAt]) {
            $payroll = Payroll::factory()->create([
                'salary_month' => $date, 'status' => $status, 'attendance_period_id' => null,
                'created_at' => '2026-11-10 10:00:00',
            ]);
            PayrollApproval::create([
                'payroll_id' => $payroll->id, 'policy_id' => $policies[0]->id,
                'status' => 'approved', 'approved_at' => $approvedAt,
            ]);
            if ($date === '2026-11-02') {
                PayrollApproval::create([
                    'payroll_id' => $payroll->id, 'policy_id' => $policies[1]->id,
                    'status' => 'approved', 'approved_at' => '2026-11-10 10:30:00',
                ]);
            }
            if ($date === '2026-11-01') {
                PayrollApproval::create([
                    'payroll_id' => $payroll->id, 'policy_id' => $policies[1]->id,
                    'status' => 'rejected', 'approved_at' => '2026-11-20 10:00:00',
                ]);
            }
        }
        $this->actingAsFinance();

        $this->getJson('/api/v1/analytics/payroll/processing-time?period=1m')
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.processing_time_trend', [[
                'month' => 'Nov 2026', 'avg_hours_to_approve' => 2.5, 'total_payrolls' => 2,
            ]]);
    }

    // ─── GAP-4g: Project Resource Utilization ───────────────────────

    public function test_project_resource_utilization_endpoint_exists(): void
    {
        $this->assertAnalyticsRouteAccessible('/api/v1/analytics/project/resource-utilization');
    }

    public function test_project_timeline_adherence_classifies_only_recorded_completions_within_deadline_cohort(): void
    {
        $this->actingAsHr();
        Company::factory()->create(['timezone' => 'Asia/Jakarta']);
        $deadline = ['start_date' => '2026-09-01', 'end_date' => '2026-11-10', 'project_leader_id' => null];
        $url = '/api/v1/analytics/projects/timeline-adherence?period=1m';
        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(16, 59));
        $onTime = Project::factory()->create($deadline + ['status' => 'active']);
        $onTime->update(['status' => 'completed']);
        Project::factory()->create($deadline + ['status' => 'active']);

        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(18, 0));
        $late = Project::factory()->create($deadline + ['status' => 'completed']);
        $onTime->update(['name' => 'Edited after completion', 'status' => 'completed']);
        Project::factory()->create($deadline + ['status' => 'completed'])->delete();
        Project::factory()->create(['end_date' => '2026-09-30', 'status' => 'completed'] + $deadline);

        $legacy = Project::factory()->create($deadline + ['status' => 'completed']);
        DB::table('projects')->where('id', $legacy->id)->update(['completed_at' => null]);

        $this->getJson($url)->assertOk()->assertJsonPath('data', [
            'adherence_rate' => 50, 'total_completed' => 2, 'on_time' => 1, 'late' => 1,
        ]);

        $onTime->update(['status' => 'active']);
        $late->update(['status' => 'active']);
        $this->assertNull($onTime->fresh()->completed_at);
        $this->getJson($url)->assertOk()->assertJsonPath('data', [
            'adherence_rate' => 0, 'total_completed' => 0, 'on_time' => 0, 'late' => 0,
        ]);

        $onTime->update(['status' => 'completed']);
        $this->getJson($url)->assertOk()->assertJsonPath('data', [
            'adherence_rate' => 0, 'total_completed' => 1, 'on_time' => 0, 'late' => 1,
        ]);
    }

    public function test_project_timeline_deadline_cohort_rolls_over_at_company_midnight(): void
    {
        Company::factory()->create(['timezone' => 'Asia/Makassar']);
        $this->actingAsHr();
        $url = '/api/v1/analytics/projects/timeline-adherence?period=ytd';
        $project = ['start_date' => '2026-12-01', 'status' => 'completed', 'project_leader_id' => null];

        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(15, 59, 59));
        Project::factory()->create(['end_date' => '2026-12-31'] + $project);
        Project::factory()->create(['end_date' => '2027-01-01'] + $project);
        Project::factory()->create(['end_date' => '2027-01-02'] + $project);

        $this->getJson($url)->assertOk()->assertJsonPath('data', [
            'adherence_rate' => 100, 'total_completed' => 1, 'on_time' => 1, 'late' => 0,
        ]);

        $this->travelTo(now('UTC')->addSecond());
        Project::factory()->create(['end_date' => '2027-01-01'] + $project);

        $this->getJson($url)->assertOk()->assertJsonPath('data', [
            'adherence_rate' => 100, 'total_completed' => 2, 'on_time' => 2, 'late' => 0,
        ]);
    }

    // ─── Permission Guard: Unauthenticated ──────────────────────────

    public function test_unauthenticated_user_cannot_access_demographics(): void
    {
        $this->getJson('/api/v1/analytics/workforce/demographics')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_user_cannot_access_correction_frequency(): void
    {
        $this->getJson('/api/v1/analytics/attendance/correction-frequency')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_user_cannot_access_leave_turnaround(): void
    {
        $this->getJson('/api/v1/analytics/leave/approval-turnaround')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_user_cannot_access_type_distribution(): void
    {
        $this->getJson('/api/v1/analytics/leave/type-distribution')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_user_cannot_access_cost_per_employee(): void
    {
        $this->getJson('/api/v1/analytics/payroll/cost-per-employee')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_user_cannot_access_processing_time(): void
    {
        $this->getJson('/api/v1/analytics/payroll/processing-time')
            ->assertUnauthorized();
    }

    public function test_unauthenticated_user_cannot_access_resource_utilization(): void
    {
        $this->getJson('/api/v1/analytics/project/resource-utilization')
            ->assertUnauthorized();
    }

    #[DataProvider('analyticsSubEndpoints')]
    public function test_analytics_sub_endpoint_requires_authentication(string $path): void
    {
        $this->getJson('/api/v1/analytics/'.$path)->assertUnauthorized();
    }

    #[DataProvider('analyticsSubEndpoints')]
    public function test_analytics_sub_endpoint_denies_users_from_the_wrong_domain(string $path): void
    {
        if (str_starts_with($path, 'payroll/')) {
            $this->actingAsHr();
        } else {
            $this->actingAsFinance();
        }

        $this->getJson('/api/v1/analytics/'.$path)->assertForbidden();
    }

    public static function analyticsSubEndpoints(): iterable
    {
        foreach (array_keys(self::snapshotEndpoints()) as $path) {
            yield $path => [$path];
        }

        foreach (['workforce/average-tenure', 'attendance/patterns', 'leave/peak-periods', 'leave/balance-trends', 'projects/timeline-adherence'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('snapshotEndpoints')]
    public function test_analytics_sub_endpoint_returns_its_snapshot(string $path, string $type, string $metric, string $periodType): void
    {
        $this->insertAnalyticsSnapshot($type, $metric, $periodType, 24);

        if ($type === 'payroll') {
            $this->actingAsFinance();
        } else {
            $this->actingAsHr();
        }

        $this->getJson('/api/v1/analytics/'.$path)
            ->assertOk()
            ->assertJsonStructure(['success', 'message', 'data'])
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', [
                'data' => [['period' => '2026-11-10', 'value' => 24, 'metadata' => ['sample_size' => 8]]],
                'average' => 24,
                'latest' => 24,
            ]);
    }

    public static function snapshotEndpoints(): array
    {
        return [
            'workforce/turnover-rate' => ['workforce/turnover-rate', 'workforce', 'turnover_rate', 'monthly'],
            'workforce/new-hire-trends' => ['workforce/new-hire-trends', 'workforce', 'new_hires', 'monthly'],
            'attendance/compliance-rate' => ['attendance/compliance-rate', 'attendance', 'compliance_rate', 'monthly'],
            'attendance/remote-office-ratio' => ['attendance/remote-office-ratio', 'attendance', 'remote_ratio', 'daily'],
            'leave/utilization-rate' => ['leave/utilization-rate', 'leave', 'utilization_rate', 'monthly'],
            'payroll/deduction-analysis' => ['payroll/deduction-analysis', 'payroll', 'deduction_rate', 'monthly'],
            'projects/task-velocity' => ['projects/task-velocity', 'project', 'task_velocity', 'monthly'],
            'projects/overdue-trends' => ['projects/overdue-trends', 'project', 'overdue_tasks', 'daily'],
        ];
    }

    public function test_average_tenure_returns_days_and_years(): void
    {
        $this->insertAnalyticsSnapshot('workforce', 'average_tenure_days', 'monthly', 730);
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/workforce/average-tenure')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', ['average_tenure_days' => 730, 'average_tenure_years' => 2]);
    }

    public function test_attendance_patterns_aggregate_matching_weekdays(): void
    {
        $member = StaffMemberProfile::factory()->create();
        foreach (['2026-11-02' => 'absent', '2026-11-09' => 'present', '2026-11-16' => 'late'] as $date => $status) {
            Attendance::factory()->for($member, 'staffMember')->create(['date' => $date, 'status' => $status]);
        }
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/attendance/patterns')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.patterns', [['day' => 'Monday', 'attendance_rate' => 66.67, 'late_rate' => 50]]);
    }

    public function test_peak_leave_periods_count_only_approved_requests_with_inclusive_dates(): void
    {
        $member = StaffMemberProfile::factory()->create();
        LeaveRequest::factory()->for($member, 'staffMember')->create([
            'status' => 'approved', 'start_date' => '2026-11-09', 'end_date' => '2026-11-11', 'total_days' => 3,
        ]);
        LeaveRequest::factory()->for($member, 'staffMember')->create([
            'status' => 'pending', 'start_date' => '2026-11-12', 'end_date' => '2026-11-12', 'total_days' => 1,
        ]);
        $this->actingAsHr();

        $this->getJson('/api/v1/analytics/leave/peak-periods')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.peak_periods', [['month' => '2026-11', 'requests' => 1, 'total_days' => 3]]);
    }

    private function insertAnalyticsSnapshot(string $type, string $metric, string $periodType, int $value): void
    {
        DB::table('analytics_snapshots')->insert([
            'metric_type' => $type,
            'metric_name' => $metric,
            'period_type' => $periodType,
            'period_start' => '2026-11-10',
            'period_end' => '2026-11-10',
            'value' => $value,
            'metadata' => '{"sample_size":8}',
            'calculated_at' => now(),
        ]);
    }
}
