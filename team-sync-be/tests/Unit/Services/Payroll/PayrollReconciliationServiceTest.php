<?php

namespace Tests\Unit\Services\Payroll;

use App\Interfaces\PayrollReconciliationRepositoryInterface;
use App\Services\Payroll\PayrollReconciliationService;
use Mockery;
use PHPUnit\Framework\TestCase;

class PayrollReconciliationServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_reconciliation_builds_payload_with_exceptions_and_summaries(): void
    {
        $repository = Mockery::mock(PayrollReconciliationRepositoryInterface::class);
        $service = new PayrollReconciliationService($repository);

        $repository->shouldReceive('getPayrollData')
            ->once()
            ->with('1')
            ->andReturn([
                'id' => 1,
                'salary_month' => '2026-05-01',
                'status' => 'approved',
                'details' => [
                    [
                        'staff_member_id' => 10,
                        'employee_name' => 'John Doe',
                        'employee_code' => 'EMP001',
                        'bank_name' => null,
                        'account_number' => null,
                        'account_holder_name' => null,
                        'final_salary' => 0,
                        'original_salary' => 10000000,
                        'deduction_amount' => 10000000,
                        'warning_flags' => ['high_late_trend'],
                    ],
                ],
                'resolutions' => [],
            ]);

        $result = $service->getReconciliation('1');

        $this->assertSame(1, $result['payroll_id']);
        $this->assertNotEmpty($result['exceptions']);
        $this->assertGreaterThan(0, $result['summary']['critical_count']);
        $this->assertContains(10, $result['summary']['critical_staff_member_ids']);
    }

    public function test_resolve_reconciliation_exception_throws_when_already_resolved(): void
    {
        $repository = Mockery::mock(PayrollReconciliationRepositoryInterface::class);
        $service = new PayrollReconciliationService($repository);

        $repository->shouldReceive('getPayrollData')
            ->once()
            ->with('1')
            ->andReturn([
                'id' => 1,
                'salary_month' => '2026-05-01',
                'status' => 'approved',
                'details' => [],
                'resolutions' => [],
            ]);

        $repository->shouldReceive('hasResolution')
            ->once()
            ->with(1, 10, 'missing_bank_account')
            ->andReturn(true);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('This exception has already been resolved.');

        $service->resolveReconciliationException('1', [
            'staff_member_id' => 10,
            'exception_type' => 'missing_bank_account',
            'resolution_action' => 'cash_payment',
            'reason' => 'Bank not ready',
        ]);
    }
}
