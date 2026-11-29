<?php

namespace Tests\Unit\Services\Payroll;

use App\Enums\LeaveType;
use App\Models\LeaveRequest;
use App\Models\StaffMemberProfile;
use App\Services\Attendance\AttendanceClassifier;
use App\Services\Payroll\PayrollReadinessEmployeeEvaluationService;
use Carbon\Carbon;
use Mockery;
use Tests\TestCase;

class PayrollReadinessEmployeeEvaluationServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_resolve_scheduled_weekdays_returns_defaults_when_no_policy(): void
    {
        $classifier = Mockery::mock(AttendanceClassifier::class);
        $service = new PayrollReadinessEmployeeEvaluationService($classifier);

        $employee = new StaffMemberProfile;
        $weekdays = $service->resolveScheduledWeekdays($employee, 'full_time');

        $this->assertSame(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], $weekdays);
    }

    public function test_resolve_scheduled_date_lookup_maps_weekdays_correctly(): void
    {
        $classifier = Mockery::mock(AttendanceClassifier::class);
        $service = new PayrollReadinessEmployeeEvaluationService($classifier);

        $startDate = Carbon::parse('2026-05-01'); // Friday
        $endDate = Carbon::parse('2026-05-04');   // Monday

        $lookup = $service->resolveScheduledDateLookup(['monday', 'friday'], $startDate, $endDate);

        $this->assertTrue($lookup['2026-05-01'] ?? false);
        $this->assertFalse(isset($lookup['2026-05-02']));
        $this->assertFalse(isset($lookup['2026-05-03']));
        $this->assertTrue($lookup['2026-05-04'] ?? false);
    }

    public function test_resolve_leave_type_value_handles_backed_enum_and_string(): void
    {
        $classifier = Mockery::mock(AttendanceClassifier::class);
        $service = new PayrollReadinessEmployeeEvaluationService($classifier);

        $leave = new LeaveRequest;
        $leave->leave_type = LeaveType::ANNUAL_LEAVE;
        $this->assertSame('annual_leave', $service->resolveLeaveTypeValue($leave));

        $leave->leave_type = 'sick_leave';
        $this->assertSame('sick_leave', $service->resolveLeaveTypeValue($leave));
    }

    public function test_has_approved_sick_proof_validates_required_fields(): void
    {
        $classifier = Mockery::mock(AttendanceClassifier::class);
        $service = new PayrollReadinessEmployeeEvaluationService($classifier);

        $leave = new LeaveRequest;
        $this->assertFalse($service->hasApprovedSickProofForReadiness($leave));

        $leave->proof_file_path = 'proofs/doc.pdf';
        $leave->proof_file_name = 'doc.pdf';
        $leave->proof_mime_type = 'application/pdf';
        $leave->proof_size_kb = 120;
        $leave->proof_uploaded_at = '2026-05-01 10:00:00';
        $leave->proof_review_status = 'approved';

        $this->assertTrue($service->hasApprovedSickProofForReadiness($leave));
    }

    public function test_normalize_readiness_buckets_sorts_and_deduplicates(): void
    {
        $classifier = Mockery::mock(AttendanceClassifier::class);
        $service = new PayrollReadinessEmployeeEvaluationService($classifier);

        $blockedIds = [5, 2, 5, 1];
        $blockedReasons = ['pending_leave_approval' => [3, 1, 3]];
        $warningFlags = ['high_late_trend' => [4, 2]];

        $normalized = $service->normalizeReadinessBuckets($blockedIds, $blockedReasons, $warningFlags);

        $this->assertSame([1, 2, 5], $normalized['blocked_staff_member_ids']);
        $this->assertSame([1, 3], $normalized['blocked_reasons']['pending_leave_approval']);
        $this->assertSame([2, 4], $normalized['warning_flags']['high_late_trend']);
    }
}
