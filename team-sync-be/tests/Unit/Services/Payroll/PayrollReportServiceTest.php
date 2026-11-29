<?php

namespace Tests\Unit\Services\Payroll;

use App\Interfaces\PayrollReportRepositoryInterface;
use App\Services\Payroll\PayrollReportService;
use Carbon\Carbon;
use Mockery;
use PHPUnit\Framework\TestCase;

class PayrollReportServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_payroll_report_rows_formats_summary_batches(): void
    {
        $repository = Mockery::mock(PayrollReportRepositoryInterface::class);
        $service = new PayrollReportService($repository);

        $fakePayroll = new class
        {
            public $id = 1;

            public $salary_month = '2026-05-01';

            public $status;

            public $payroll_details_count = 5;

            public $total_amount = 50000000;

            public $payment_date = '2026-05-28';

            public $created_at;

            public function __construct()
            {
                $this->status = new class
                {
                    public $value = 'paid';
                };
                $this->created_at = Carbon::parse('2026-05-25 10:00:00');
            }
        };

        $repository->shouldReceive('getPayrollReportBatches')
            ->once()
            ->with(['status' => 'all'])
            ->andReturn(collect([$fakePayroll]));

        $rows = $service->getPayrollReportRows(['status' => 'all']);

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['payroll_id']);
        $this->assertSame('Paid', $rows[0]['status']);
        $this->assertSame(5, $rows[0]['total_employee']);
        $this->assertSame(50000000.0, $rows[0]['total_amount']);
    }
}
