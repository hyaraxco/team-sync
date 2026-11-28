<?php

namespace App\Http\Requests\Performance;

use App\Models\PerformanceFeedback;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', [PerformanceFeedback::class, (int) $this->input('staff_member_id')]) ?? false;
    }

    public function rules(): array
    {
        return [
            'staff_member_id' => 'required|exists:staff_member_profiles,id',
            'feedback_type' => 'required|in:positive,constructive,general',
            'category' => 'nullable|string|max:255',
            'content' => 'required|string',
            'is_private' => 'boolean',
            'linked_goal_id' => [
                'nullable',
                Rule::exists('performance_goals', 'id')->where(function ($query) {
                    $query->where('staff_member_id', (int) $this->input('staff_member_id'));
                }),
            ],
        ];
    }
}
