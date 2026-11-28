<?php

namespace App\DTOs;

class HybridScheduleOverrideDto
{
    public function __construct(
        public readonly string $date,
        public readonly string $plannedWorkMode,
        public readonly string $reason,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self($data['date'], $data['planned_work_mode'], $data['reason']);
    }

    public function toArray(int $staffMemberId): array
    {
        return [
            'staff_member_id' => $staffMemberId,
            'date' => $this->date,
            'planned_work_mode' => $this->plannedWorkMode,
            'reason' => $this->reason,
            'status' => 'pending',
            'requested_by' => $staffMemberId,
        ];
    }
}
