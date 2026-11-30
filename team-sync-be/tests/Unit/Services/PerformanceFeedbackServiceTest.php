<?php

namespace Tests\Unit\Services;

use App\Interfaces\PerformanceFeedbackRepositoryInterface;
use App\Models\User;
use App\Services\Performance\PerformanceFeedbackService;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PerformanceFeedbackServiceTest extends TestCase
{
    #[DataProvider('recipientAccessCases')]
    public function test_feedback_permission_and_recipient_scope(
        bool $canGive,
        bool $canListStaff,
        bool $isPrivileged,
        ?bool $isManaged,
        bool $allowed,
    ): void {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('can')->with('feedback-give')->andReturn($canGive);
        $user->shouldReceive('can')->with('staff-member-list')->andReturn($canListStaff);
        $user->shouldReceive('hasAnyRole')->with(['hr', 'superadmin'])->andReturn($isPrivileged);
        $repository = Mockery::mock(PerformanceFeedbackRepositoryInterface::class);
        if ($isManaged === null) {
            $repository->shouldNotReceive('isInManagedTeams');
        } else {
            $repository->shouldReceive('isInManagedTeams')->once()->with($user, 42)->andReturn($isManaged);
        }

        $this->assertSame($allowed, (new PerformanceFeedbackService($repository))->canGiveFeedbackTo($user, 42));
    }

    public static function recipientAccessCases(): array
    {
        return [
            'directory access cannot replace feedback permission' => [false, true, false, null, false],
            'privileged role cannot replace feedback permission' => [false, false, true, null, false],
            'directory access bypasses team scope' => [true, true, false, null, true],
            'privileged role bypasses team scope' => [true, false, true, null, true],
            'manager can give feedback within scope' => [true, false, false, true, true],
            'manager cannot give feedback outside scope' => [true, false, false, false, false],
        ];
    }
}
