<?php

namespace Tests\Unit\Policies;

use App\Interfaces\PerformanceFeedbackRepositoryInterface;
use App\Models\User;
use App\Policies\PerformanceFeedbackPolicy;
use App\Services\Performance\PerformanceFeedbackService;
use Mockery;
use Tests\TestCase;

class PerformanceFeedbackPolicyTest extends TestCase
{
    public function test_feedback_creation_is_allowed_only_for_the_manager_scoped_recipient(): void
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('can')->with('feedback-give')->andReturnTrue();
        $user->shouldReceive('can')->with('staff-member-list')->andReturnFalse();
        $user->shouldReceive('hasAnyRole')->with(['hr', 'superadmin'])->andReturnFalse();
        $repository = Mockery::mock(PerformanceFeedbackRepositoryInterface::class);
        $repository->shouldReceive('isInManagedTeams')->with($user, 42)->andReturnTrue();
        $repository->shouldReceive('isInManagedTeams')->with($user, 43)->andReturnFalse();
        $policy = new PerformanceFeedbackPolicy(new PerformanceFeedbackService($repository));

        $this->assertTrue($policy->create($user, 42));
        $this->assertFalse($policy->create($user, 43));
    }
}
