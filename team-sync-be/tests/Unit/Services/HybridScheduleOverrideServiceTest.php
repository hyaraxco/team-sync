<?php

namespace Tests\Unit\Services;

use App\DTOs\HybridScheduleOverrideDecisionDto;
use App\Interfaces\HybridWorkScheduleRepositoryInterface;
use App\Models\HybridScheduleOverride;
use App\Models\StaffMemberProfile;
use App\Services\Attendance\HybridScheduleOverrideService;
use App\Services\Attendance\HybridScheduleOverrideStateException;
use Illuminate\Auth\Access\AuthorizationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HybridScheduleOverrideServiceTest extends TestCase
{
    #[DataProvider('blockedDecisions')]
    public function test_blocked_override_decisions_do_not_write(string $decision, string $status, bool $manageable, string $exception): void
    {
        $override = new HybridScheduleOverride(['status' => $status]);
        $repository = Mockery::mock(HybridWorkScheduleRepositoryInterface::class);
        $repository->shouldReceive('canManageOverride')->with($override)->andReturn($manageable);
        $repository->shouldNotReceive('updateOverride');
        $service = new HybridScheduleOverrideService($repository);

        $this->expectException($exception);

        match ($decision) {
            'approve' => $service->approve($override, null),
            'reject' => $service->reject($override, 'Office coverage required'),
        };
    }

    public static function blockedDecisions(): array
    {
        return [
            'out-of-scope approval' => ['approve', 'pending', false, AuthorizationException::class],
            'out-of-scope rejection' => ['reject', 'pending', false, AuthorizationException::class],
            'rejected override cannot be approved' => ['approve', 'rejected', true, HybridScheduleOverrideStateException::class],
            'approved override cannot be rejected' => ['reject', 'approved', true, HybridScheduleOverrideStateException::class],
        ];
    }

    #[DataProvider('approvers')]
    public function test_pending_approval_records_status_and_optional_approver(?int $approverId): void
    {
        $override = new HybridScheduleOverride(['status' => 'pending']);
        $approver = $approverId === null ? null : (new StaffMemberProfile)->forceFill(['id' => $approverId]);
        $repository = Mockery::mock(HybridWorkScheduleRepositoryInterface::class);
        $repository->shouldReceive('canManageOverride')->with($override)->andReturnTrue();
        $repository->shouldReceive('updateOverride')->once()
            ->with($override, Mockery::type(HybridScheduleOverrideDecisionDto::class))
            ->andReturnUsing(fn (HybridScheduleOverride $record, HybridScheduleOverrideDecisionDto $decision) => $record->fill($decision->toArray()));

        $result = (new HybridScheduleOverrideService($repository))->approve($override, $approver);

        $this->assertSame('approved', $result->status);
        $this->assertSame($approverId, $result->approved_by);
    }

    public static function approvers(): array
    {
        return ['with profile' => [17], 'without profile' => [null]];
    }

    public function test_pending_rejection_records_notes_instead_of_approval_metadata(): void
    {
        $override = new HybridScheduleOverride(['status' => 'pending']);
        $repository = Mockery::mock(HybridWorkScheduleRepositoryInterface::class);
        $repository->shouldReceive('canManageOverride')->with($override)->andReturnTrue();
        $repository->shouldReceive('updateOverride')->once()
            ->with($override, Mockery::type(HybridScheduleOverrideDecisionDto::class))
            ->andReturnUsing(fn (HybridScheduleOverride $record, HybridScheduleOverrideDecisionDto $decision) => $record->fill($decision->toArray()));

        $result = (new HybridScheduleOverrideService($repository))->reject($override, 'Office coverage required');

        $this->assertSame('rejected', $result->status);
        $this->assertSame('Office coverage required', $result->review_notes);
        $this->assertNull($result->approved_at);
    }
}
