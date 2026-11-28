<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Performance\PerformanceFeedbackService;

class PerformanceFeedbackPolicy
{
    public function __construct(
        private readonly PerformanceFeedbackService $feedbackService
    ) {}

    public function create(User $user, int $staffMemberId): bool
    {
        return $this->feedbackService->canGiveFeedbackTo($user, $staffMemberId);
    }
}
