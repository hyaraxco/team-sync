<?php

namespace App\Http\Resources\Performance;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FeedbackRecipientResource extends JsonResource
{
    /**
     * Transform the resource into a minimal recipient payload.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->user?->name ?? $this->full_name,
            'job_title' => $this->jobInformation?->job_title,
        ];
    }
}
