<?php

namespace App\DTOs;

class HybridScheduleOverrideFilterDto
{
    public function __construct(
        public readonly int $perPage,
        public readonly ?string $search,
        public readonly ?string $status,
        public readonly ?string $dateFrom,
        public readonly ?string $dateTo,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['per_page'] ?? 15),
            $data['search'] ?? null,
            $data['status'] ?? null,
            $data['date_from'] ?? null,
            $data['date_to'] ?? null,
        );
    }
}
