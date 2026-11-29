<?php

namespace Tests\Unit\Services\Payroll;

use App\Interfaces\PayrollNotificationRepositoryInterface;
use App\Models\Payroll;
use App\Services\Payroll\PayrollNotificationService;
use Mockery;
use PHPUnit\Framework\TestCase;

class PayrollNotificationServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_resend_notifications_delegates_to_repository(): void
    {
        $repository = Mockery::mock(PayrollNotificationRepositoryInterface::class);
        $service = new PayrollNotificationService($repository);

        $payroll = new Payroll;
        $repository->shouldReceive('resendNotifications')
            ->once()
            ->with('1', 5)
            ->andReturn($payroll);

        $result = $service->resendNotifications('1', 5);

        $this->assertSame($payroll, $result);
    }

    public function test_get_notification_delivery_summary_delegates_to_repository(): void
    {
        $repository = Mockery::mock(PayrollNotificationRepositoryInterface::class);
        $service = new PayrollNotificationService($repository);

        $summary = ['total_recipients' => 10, 'sent_count' => 9];
        $repository->shouldReceive('getDeliverySummary')
            ->once()
            ->with('1')
            ->andReturn($summary);

        $result = $service->getNotificationDeliverySummary('1');

        $this->assertSame($summary, $result);
    }
}
