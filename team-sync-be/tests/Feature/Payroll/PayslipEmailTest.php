<?php

namespace Tests\Feature\Payroll;

use App\Interfaces\PayrollRepositoryInterface;
use App\Mail\PayslipMail;
use App\Models\Attendance;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\MinimalPayrollE2ESeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ActivatesLicense;
use Tests\TestCase;

class PayslipEmailTest extends TestCase
{
    use ActivatesLicense, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateTestLicense();

        // Freeze time past the attendance cutoff day (seeder sets cutoff_day=1)
        Carbon::setTestNow('2026-05-02 09:00:00');

        $this->seed(MinimalPayrollE2ESeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unauthenticated_user_cannot_email_payslip(): void
    {
        Mail::fake();

        $this->postJson('/api/v1/payslips/1/email')
            ->assertStatus(401);

        Mail::assertNothingQueued();
    }

    public function test_employee_can_email_own_payslip(): void
    {
        $employee = User::where('email', 'agung@teamsync.com')->firstOrFail();
        $payroll = $this->createPaidPayrollForCurrentMonth();

        $employeePayslip = $payroll->payrollDetails()
            ->where('staff_member_id', $employee->staffMemberProfile->id)
            ->firstOrFail();

        Mail::fake();

        Sanctum::actingAs($employee);

        $this->postJson("/api/v1/payslips/{$employeePayslip->id}/email")
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Payslip emailed successfully',
            ]);

        Mail::assertQueued(PayslipMail::class, function (PayslipMail $mail) use ($employee, $employeePayslip): bool {
            $attachments = $mail->attachments();
            $attachment = $attachments[0] ?? null;
            $attachmentData = $attachment?->attachWith(
                fn () => null,
                fn (callable $data) => $data(),
            );

            return $mail->hasTo($employee->email, $employee->name)
                && $mail->envelope()->subject === 'Payslip '.now()->format('F Y')
                && count($attachments) === 1
                && $attachment->as === 'payslip-'.$employeePayslip->id.'.pdf'
                && $attachment->mime === 'application/pdf'
                && is_string($attachmentData)
                && str_starts_with($attachmentData, '%PDF-');
        });
    }

    public function test_employee_cannot_email_other_payslip(): void
    {
        $employee = User::where('email', 'agung@teamsync.com')->firstOrFail();
        $otherStaffMemberProfile = $this->createSecondEmployeeWithAttendance();
        $payroll = $this->createPaidPayrollForCurrentMonth();

        $otherPayslip = $payroll->payrollDetails()
            ->where('staff_member_id', $otherStaffMemberProfile->id)
            ->firstOrFail();

        Mail::fake();

        Sanctum::actingAs($employee);

        $this->postJson("/api/v1/payslips/{$otherPayslip->id}/email")
            ->assertStatus(422);

        Mail::assertNothingQueued();
    }

    private function createAttendanceForEmployee(StaffMemberProfile $staffMemberProfile): void
    {
        $month = now()->startOfMonth();
        $monthEnd = $month->copy()->endOfMonth();
        $cursor = $month->copy();

        while ($cursor->lte($monthEnd)) {
            if (! $cursor->isWeekend()) {
                $attendance = Attendance::query()
                    ->where('staff_member_id', $staffMemberProfile->id)
                    ->whereDate('date', $cursor->toDateString())
                    ->first();

                if ($attendance) {
                    $attendance->update([
                        'check_in' => $this->localAttendanceTime($cursor->format('Y-m-d').' 08:00:00'),
                        'check_out' => $this->localAttendanceTime($cursor->format('Y-m-d').' 17:00:00'),
                        'status' => 'present',
                        'notes' => 'Admin role payslip test attendance',
                    ]);
                } else {
                    Attendance::create([
                        'staff_member_id' => $staffMemberProfile->id,
                        'date' => $cursor->toDateString(),
                        'check_in' => $this->localAttendanceTime($cursor->format('Y-m-d').' 08:00:00'),
                        'check_out' => $this->localAttendanceTime($cursor->format('Y-m-d').' 17:00:00'),
                        'status' => 'present',
                        'notes' => 'Admin role payslip test attendance',
                    ]);
                }
            }

            $cursor->addDay();
        }
    }

    private function createSecondEmployeeWithAttendance(): StaffMemberProfile
    {
        return StaffMemberProfile::withoutSyncingToSearch(function () {
            $staffMemberProfile = StaffMemberProfile::factory()->create();

            $staffMemberProfile->jobInformation()->create([
                'staff_member_id' => $staffMemberProfile->id,
                'job_title' => 'QA Engineer',
                'years_experience' => 3,
                'status' => 'active',
                'employment_type' => 'full_time',
                'work_location' => 'remote',
                'start_date' => '2024-01-01',
                'monthly_salary' => 9000000,
                'skill_level' => 'intermediate',
            ]);

            $staffMemberProfile->bankInformation()->create([
                'staff_member_id' => $staffMemberProfile->id,
                'bank_name' => 'Mandiri',
                'account_number' => '4455667788',
                'account_holder_name' => 'Second Payslip Employee',
                'account_type' => 'saving',
            ]);

            $this->createAttendanceForEmployee($staffMemberProfile);

            return $staffMemberProfile;
        });
    }

    private function createPaidPayrollForCurrentMonth()
    {
        StaffMemberProfile::query()
            ->whereHas('jobInformation', function ($query) {
                $query->where('status', 'active');
            })
            ->get()
            ->each(function (StaffMemberProfile $staffMemberProfile) {
                $this->createAttendanceForEmployee($staffMemberProfile);
            });

        $repository = app(PayrollRepositoryInterface::class);
        $salaryMonth = now()->startOfMonth()->format('Y-m');
        $this->seedBpjsPayroll($salaryMonth);
        $payroll = $repository->generatePayroll($salaryMonth);
        $repository->approvePayroll($payroll->id);

        return $repository->markAsPaid($payroll->id, now()->endOfMonth()->toDateString());
    }
}
