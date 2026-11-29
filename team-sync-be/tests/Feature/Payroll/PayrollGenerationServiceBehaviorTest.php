<?php

namespace Tests\Feature\Payroll;

use App\Enums\PayrollStatus;
use App\Exceptions\PayrollStateException;
use App\Models\Attendance;
use App\Models\AttendancePeriod;
use App\Models\JobInformation;
use App\Models\OvertimeRecord;
use App\Models\Payroll;
use App\Models\PayrollActivityLog;
use App\Models\PayrollDetail;
use App\Models\PayrollSetting;
use App\Models\StaffMemberProfile;
use App\Models\User;
use App\Services\Payroll\PayrollGenerationService;
use Carbon\Carbon;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PtkpAmountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxBracketSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class PayrollGenerationServiceBehaviorTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    private PayrollGenerationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateTestLicense();

        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
            TaxBracketSeeder::class,
            BpjsRateSeeder::class,
            PtkpAmountSeeder::class,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();

        $this->service = app(PayrollGenerationService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_generate_payroll_assembles_details_totals_rounding_and_audit_trail(): void
    {
        Carbon::setTestNow('2026-04-28 09:00:00');
        PayrollSetting::current()->update([
            'attendance_cutoff_day' => 25,
            'absent_deduction_rate' => 1.0,
            'rounding_mode' => 'floor',
            'rounding_unit' => 1000,
        ]);

        $actor = User::factory()->create();
        $actor->assignRole(Role::findByName('finance', 'sanctum'));

        $fullEmployee = $this->createActiveEmployeeWithWeekdayAttendance(
            Carbon::create(2026, 4, 1),
            10_000_000,
            'TK/0',
            '12.345.678.9-012.000'
        );
        $absentEmployee = $this->createActiveEmployeeWithWeekdayAttendance(
            Carbon::create(2026, 4, 1),
            8_000_000,
            'K/1',
            '12.345.678.9-012.001'
        );

        Attendance::query()
            ->where('staff_member_id', $absentEmployee->id)
            ->orderBy('date')
            ->limit(2)
            ->update([
                'status' => 'absent',
                'check_in' => null,
                'check_out' => null,
            ]);

        OvertimeRecord::factory()->approved()->workday()->create([
            'staff_member_id' => $fullEmployee->id,
            'date' => '2026-04-08',
            'hours' => 2,
        ]);

        $this->seedBpjsPayroll('2026-04');

        $payroll = $this->service->generatePayroll('2026-04', $actor->id);

        $this->assertSame(PayrollStatus::PENDING, $payroll->status);
        $this->assertSame(2, $payroll->processed_count);
        $this->assertSame('2026-04-01', $payroll->salary_month->toDateString());
        $this->assertNotNull($payroll->payrollSettingVersion);
        $this->assertSame('locked', $payroll->attendancePeriod->status);
        $this->assertCount(2, $payroll->payrollDetails);

        $fullDetail = $payroll->payrollDetails->firstWhere('staff_member_id', $fullEmployee->id);
        $absentDetail = $payroll->payrollDetails->firstWhere('staff_member_id', $absentEmployee->id);

        $this->assertNotNull($fullDetail);
        $this->assertNotNull($absentDetail);
        $this->assertGreaterThan(0, (float) $fullDetail->overtime_amount);
        $this->assertSame(0.0, (float) $fullDetail->deduction_amount);
        $this->assertSame(2, (int) $absentDetail->absent_days);
        $this->assertGreaterThan(0, (float) $absentDetail->deduction_amount);

        foreach ([$fullDetail, $absentDetail] as $detail) {
            $cash = max(0.0, (float) $detail->original_salary - (float) $detail->deduction_amount)
                + (float) $detail->overtime_amount
                + (float) $detail->taxable_adjustment_amount;
            $employeeBpjs = (float) $detail->bpjs_tk_employee + (float) $detail->bpjs_kes_employee;
            $expectedRoundedNet = (float) (floor(($cash - $employeeBpjs - (float) $detail->pph21_amount) / 1000) * 1000);

            $this->assertSame($expectedRoundedNet, (float) $detail->final_salary);
            $this->assertSame(0, (int) $detail->final_salary % 1000);
        }

        $this->assertSame(18_000_000.0, (float) $payroll->payrollDetails->sum('original_salary'));
        $this->assertGreaterThan(0, (float) $payroll->payrollDetails->sum('pph21_amount'));
        $this->assertSame(
            (float) $fullDetail->final_salary + (float) $absentDetail->final_salary,
            (float) $payroll->payrollDetails->sum('final_salary')
        );

        $log = PayrollActivityLog::query()
            ->where('payroll_id', $payroll->id)
            ->where('event_type', 'generated')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(2, $log->metadata['employee_count']);
        $this->assertSame('floor', $log->metadata['settings_snapshot']['rounding_mode']);
        $this->assertSame(1000, $log->metadata['settings_snapshot']['rounding_unit']);
    }

    public function test_generate_payroll_rolls_back_transaction_when_withholding_exceeds_available_cash(): void
    {
        Carbon::setTestNow('2026-04-28 09:00:00');
        PayrollSetting::current()->update([
            'attendance_cutoff_day' => 25,
            'absent_deduction_rate' => 2.0,
            'rounding_mode' => 'none',
        ]);

        $employee = $this->createActiveEmployeeWithWeekdayAttendance(
            Carbon::create(2026, 4, 1),
            10_000_000,
            'TK/0',
            '12.345.678.9-012.002'
        );

        // Mark all attendance days absent so cash pay is 0 while employee BPJS withholding > 0.
        Attendance::query()
            ->where('staff_member_id', $employee->id)
            ->update([
                'status' => 'absent',
                'check_in' => null,
                'check_out' => null,
            ]);

        $this->seedBpjsPayroll('2026-04');

        try {
            $this->service->generatePayroll('2026-04');
            $this->fail('Expected PayrollStateException when withholding exceeds available cash.');
        } catch (PayrollStateException $e) {
            $this->assertStringContainsString('Withholding exceeds available cash', $e->getMessage());
        }

        $this->assertSame(0, Payroll::query()->count());
        $this->assertSame(0, PayrollDetail::query()->count());
        $this->assertSame(0, AttendancePeriod::query()->count());
    }

    public function test_generate_payroll_rejects_missing_bpjs_inputs_before_creating_draft(): void
    {
        Carbon::setTestNow('2026-04-28 09:00:00');
        PayrollSetting::current()->update(['attendance_cutoff_day' => 25]);

        $this->createActiveEmployeeWithWeekdayAttendance(
            Carbon::create(2026, 4, 1),
            9_000_000,
            'TK/0',
            '12.345.678.9-012.003'
        );

        try {
            $this->service->generatePayroll('2026-04');
            $this->fail('Expected exception when verified BPJS inputs are missing.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Verified BPJS payroll inputs are missing for 2026-04', $e->getMessage());
        }

        $this->assertSame(0, Payroll::query()->count());
        $this->assertSame(0, AttendancePeriod::query()->count());
    }

    private function createActiveEmployeeWithWeekdayAttendance(
        Carbon $month,
        int $monthlySalary,
        string $ptkpStatus,
        string $npwp
    ): StaffMemberProfile {
        return StaffMemberProfile::withoutSyncingToSearch(function () use ($month, $monthlySalary, $ptkpStatus, $npwp) {
            $employee = StaffMemberProfile::factory()->create([
                'ptkp_status' => $ptkpStatus,
                'npwp' => $npwp,
            ]);

            JobInformation::factory()
                ->forEmployee($employee)
                ->active()
                ->state([
                    'monthly_salary' => $monthlySalary,
                    'status' => 'active',
                    'employment_type' => 'full_time',
                ])
                ->create();

            $cursor = $month->copy()->startOfMonth();
            $end = $month->copy()->endOfMonth();

            while ($cursor->lte($end)) {
                if (! $cursor->isWeekend()) {
                    Attendance::create([
                        'staff_member_id' => $employee->id,
                        'date' => $cursor->toDateString(),
                        'check_in' => $this->localAttendanceTime($cursor->format('Y-m-d').' 08:00:00'),
                        'check_out' => $this->localAttendanceTime($cursor->format('Y-m-d').' 17:00:00'),
                        'status' => 'present',
                        'notes' => 'Behavior test attendance',
                    ]);
                }
                $cursor->addDay();
            }

            return $employee;
        });
    }
}
