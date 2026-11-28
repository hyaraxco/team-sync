<?php

namespace App\DTOs;

class HybridScheduleOverrideDecisionDto
{
    public function __construct(
        public readonly ?int $approvedBy = null,
        public readonly ?string $reviewNotes = null,
        public readonly bool $approved = false,
    ) {}

    public function toArray(): array
    {
        return $this->approved
            ? ['status' => 'approved', 'approved_by' => $this->approvedBy, 'approved_at' => now()]
            : ['status' => 'rejected', 'review_notes' => $this->reviewNotes];
    }
}
