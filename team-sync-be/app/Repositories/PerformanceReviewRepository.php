<?php

namespace App\Repositories;

use App\Helpers\PerformanceRatingHelper;
use App\Interfaces\PerformanceReviewRepositoryInterface;
use App\Models\Attendance;
use App\Models\PerformanceFeedback;
use App\Models\PerformanceGoal;
use App\Models\PerformanceOutcomeRule;
use App\Models\PerformanceReview;
use App\Models\PerformanceReviewCycle;
use App\Models\PerformanceReviewResponse;
use App\Models\PerformanceReviewSection;
use App\Models\PerformanceReviewTemplate;
use App\Models\StaffMemberProfile;
use App\Models\User;
use App\Services\Performance\PerformanceOutcomeService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PerformanceReviewRepository implements PerformanceReviewRepositoryInterface
{
    /**
     * Valid status transitions for review cycles.
     *
     * Lifecycle: draft → active → completed → archived
     * Any status can transition to 'cancelled'.
     */
    private const VALID_STATUS_TRANSITIONS = [
        'draft' => ['active', 'cancelled'],
        'active' => ['completed', 'cancelled'],
        'completed' => ['archived', 'cancelled'],
        'archived' => [],
        'cancelled' => [],
    ];

    public function getCycles(array $filters = []): LengthAwarePaginator
    {
        $query = PerformanceReviewCycle::query();

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['cycle_type'])) {
            $query->where('cycle_type', $filters['cycle_type']);
        }

        return $query->orderBy('start_date', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function getCycleById(int $id)
    {
        return PerformanceReviewCycle::with([
            'reviews.staffMember.user',
            'reviews.reviewer.user.roles',
            'reviews.staffMember.jobInformation',
            'reviews.reviewer.jobInformation',
        ])->findOrFail($id);
    }

    public function createCycle(array $data)
    {
        // Validate initial status — new cycles must start as 'draft'
        $initialStatus = $data['status'] ?? 'draft';
        if ($initialStatus !== 'draft') {
            throw new \InvalidArgumentException(
                "New review cycle must start with status 'draft'. Got: '{$initialStatus}'"
            );
        }

        $data['status'] = 'draft';

        return PerformanceReviewCycle::create($data);
    }

    public function updateCycle(int $id, array $data)
    {
        $cycle = PerformanceReviewCycle::findOrFail($id);

        // Validate status transition if status is being changed
        if (isset($data['status']) && $data['status'] !== $cycle->status) {
            $this->validateStatusTransition($cycle->status, $data['status']);
        }

        $cycle->update($data);

        return $cycle;
    }

    /**
     * Validate that the status transition is allowed.
     *
     * @throws \InvalidArgumentException if transition is invalid
     */
    private function validateStatusTransition(string $from, string $to): void
    {
        $allowed = self::VALID_STATUS_TRANSITIONS[$from] ?? [];

        if (! in_array($to, $allowed)) {
            throw new \InvalidArgumentException(
                "Invalid status transition from '{$from}' to '{$to}'. "
                .'Allowed transitions: '.implode(', ', $allowed ?: ['none (terminal state)'])
            );
        }
    }

    public function deleteCycle(int $id): bool
    {
        $cycle = PerformanceReviewCycle::withCount('reviews')->findOrFail($id);

        // Prevent deletion when reviews exist — would orphan review records
        $reviewCount = $cycle->reviews_count;
        if ($reviewCount > 0) {
            throw new \RuntimeException(
                "Cannot delete review cycle '{$cycle->name}' — it has {$reviewCount} associated review(s). "
                .'Please delete or move the reviews first, or archive the cycle instead.'
            );
        }

        return $cycle->delete();
    }

    public function getActiveStaffMembersForReview(int $cycleId)
    {
        $cycle = $this->getCycleById($cycleId);
        $existingReviewStaffIds = $cycle->reviews()->pluck('staff_member_id')->toArray();

        return StaffMemberProfile::with('jobInformation')
            ->whereHas('jobInformation', function ($q) {
                $q->where('status', 'active');
            })
            ->whereNotIn('id', $existingReviewStaffIds)
            ->get();
    }

    public function getDefaultTemplateId(): ?int
    {
        return PerformanceReviewTemplate::where('is_default', true)->first()?->id;
    }

    public function getHrUsers()
    {
        return User::role('hr')->get();
    }

    public function getGoalsForReview(int $staffMemberId, int $reviewId, $cycle)
    {
        [$cycleStart, $cycleEnd] = $this->cycleWindow($cycle);

        return PerformanceGoal::where('staff_member_id', $staffMemberId)
            ->where(function ($q) use ($reviewId, $cycleStart, $cycleEnd) {
                $q->where('linked_review_id', $reviewId)
                    ->orWhere(function ($dateQ) use ($cycleStart, $cycleEnd) {
                        $dateQ->whereBetween('start_date', [$cycleStart, $cycleEnd])
                            ->orWhereBetween('created_at', [$cycleStart, $cycleEnd]);
                    });
            })
            ->get(['id', 'status', 'completed_at', 'due_date']);
    }

    /**
     * Resolve the inclusive date window of a review cycle.
     *
     * The model casts start_date/end_date to Carbon, so string concatenation such
     * as `$cycle->end_date.' 23:59:59'` produced malformed bounds
     * ("2026-03-31 00:00:00 23:59:59") and silently dropped last-day records
     * (team-sync-6g5). Carbon::parse keeps this non-mutating and tolerant of
     * callers that pass raw date strings.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function cycleWindow($cycle): array
    {
        return [
            Carbon::parse($cycle->start_date)->startOfDay(),
            Carbon::parse($cycle->end_date)->endOfDay(),
        ];
    }

    /**
     * Build an empty paginated result for accounts with no staff profile.
     *
     * Callers pass '' when the authenticated user has no StaffMemberProfile.
     * Such an account can never own or review anything, so an empty page is the
     * correct answer. Returning it here keeps the repository contract
     * (LengthAwarePaginator) intact and matches the shape the frontend expects.
     */
    private function emptyPaginator(array $filters): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            items: [],
            total: 0,
            perPage: (int) ($filters['per_page'] ?? 15),
            currentPage: (int) ($filters['page'] ?? 1),
        );
    }

    public function getPositiveFeedbackCount(int $staffMemberId, $cycle): int
    {
        [$cycleStart, $cycleEnd] = $this->cycleWindow($cycle);

        return PerformanceFeedback::where('staff_member_id', $staffMemberId)
            ->where('feedback_type', 'positive')
            ->whereBetween('created_at', [$cycleStart, $cycleEnd])
            ->count();
    }

    public function getReviewsForEmployee(string $employeeId, array $filters = []): LengthAwarePaginator
    {
        // No staff profile (e.g. an account without an employee record) owns no
        // reviews. Return an empty page instead of querying for a non-existent id.
        if ($employeeId === '') {
            return $this->emptyPaginator($filters);
        }

        $query = PerformanceReview::with(['cycle', 'reviewer.user'])
            ->where('staff_member_id', $employeeId);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['cycle_id'])) {
            $query->where('cycle_id', $filters['cycle_id']);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function getReviewsForManager(string $managerId, array $filters = []): LengthAwarePaginator
    {
        // An account without a staff profile is nobody's assigned reviewer, so
        // it has no team reviews. Empty page, not an empty-string id query.
        if ($managerId === '') {
            return $this->emptyPaginator($filters);
        }

        $query = PerformanceReview::with(['cycle', 'staffMember.user'])
            ->where('reviewer_id', $managerId);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['cycle_id'])) {
            $query->where('cycle_id', $filters['cycle_id']);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function getReviewById(int $id)
    {
        return PerformanceReview::with(['cycle', 'staffMember.user', 'reviewer.user.roles', 'responses.section', 'calibrator', 'outcomeRule'])
            ->findOrFail($id);
    }

    public function createReview(array $data)
    {
        if (isset($data['reviewer_id']) && isset($data['staff_member_id']) && $data['reviewer_id'] == $data['staff_member_id']) {
            $data['reviewer_id'] = null;
        }

        return PerformanceReview::create($data);
    }

    public function updateReview(int $id, array $data)
    {
        $review = $this->getReviewById($id);
        $review->update($data);

        return $review;
    }

    public function submitSelfAssessment(int $reviewId, array $responses, array $data)
    {
        return DB::transaction(function () use ($reviewId, $responses) {
            $review = $this->lockReviewForStatus($reviewId, 'pending_self');

            foreach ($responses as $response) {
                PerformanceReviewResponse::updateOrCreate(
                    ['review_id' => $reviewId, 'section_id' => $response['section_id']],
                    [
                        'self_rating' => $response['rating'],
                        'self_comments' => $response['comments'] ?? null,
                    ]
                );
            }

            $review->update([
                'status' => 'pending_manager',
                'self_assessment_submitted_at' => now(),
            ]);

            return $review;
        });
    }

    public function submitManagerAssessment(int $reviewId, array $responses, array $data)
    {
        return DB::transaction(function () use ($reviewId, $responses) {
            $review = $this->lockReviewForStatus($reviewId, 'pending_manager');

            foreach ($responses as $response) {
                PerformanceReviewResponse::updateOrCreate(
                    ['review_id' => $reviewId, 'section_id' => $response['section_id']],
                    [
                        'manager_rating' => $response['rating'],
                        'manager_comments' => $response['comments'] ?? null,
                    ]
                );
            }

            $managerRating = PerformanceRatingHelper::calculateManagerRating($reviewId);
            $calculated = PerformanceRatingHelper::calculateFinalRating($reviewId);

            $review->update([
                'status' => 'pending_calibration',
                'manager_assessment_submitted_at' => now(),
                'manager_recommended_rating' => $managerRating,
                'final_rating' => $calculated['final_rating'],
                'final_rating_label' => $calculated['final_rating_label'],
            ]);

            return $review->fresh()->load(['cycle', 'staffMember.user', 'reviewer.user', 'responses.section', 'calibrator']);
        });
    }

    public function calibrateReview(int $reviewId, array $responses, array $data)
    {
        return DB::transaction(function () use ($reviewId, $responses) {
            $review = $this->lockReviewForStatus($reviewId, 'pending_calibration');

            $authUser = Auth::user();
            $currentStaffId = $authUser?->staffMemberProfile?->id;
            if ($currentStaffId && $review->staff_member_id == $currentStaffId) {
                abort(403, 'Cannot calibrate your own review');
            }

            foreach ($responses as $response) {
                PerformanceReviewResponse::updateOrCreate(
                    ['review_id' => $reviewId, 'section_id' => $response['section_id']],
                    [
                        'final_rating' => $response['rating'],
                    ]
                );
            }

            $calculated = PerformanceRatingHelper::calculateFinalRating($reviewId);

            $review->update([
                'status' => 'completed',
                'calibrated_at' => now(),
                'calibrated_by' => $authUser?->id,
                'final_rating' => $calculated['final_rating'],
                'final_rating_label' => $calculated['final_rating_label'],
                'completed_at' => now(),
            ]);

            $review = app(PerformanceOutcomeService::class)->applyOutcome($review);

            return $review->fresh()->load(['cycle', 'staffMember.user', 'reviewer.user', 'responses.section', 'calibrator', 'outcomeRule']);
        });
    }

    private function lockReviewForStatus(int $reviewId, string $expectedStatus): PerformanceReview
    {
        $review = PerformanceReview::whereKey($reviewId)->lockForUpdate()->firstOrFail();
        if ($review->status !== $expectedStatus) {
            abort(422, "Review must be in {$expectedStatus} status to continue");
        }

        return $review->load(['cycle', 'staffMember.user', 'reviewer.user', 'responses.section', 'calibrator']);
    }

    public function getReviewsPendingCalibration(array $filters = []): LengthAwarePaginator
    {
        $query = PerformanceReview::with(['cycle', 'staffMember.user', 'reviewer.user'])
            ->where('status', 'pending_calibration');

        if (isset($filters['cycle_id'])) {
            $query->where('cycle_id', $filters['cycle_id']);
        }

        $authUser = Auth::user();
        $currentStaffId = $authUser?->staffMemberProfile?->id;
        if ($currentStaffId) {
            $query->where('staff_member_id', '!=', $currentStaffId);
        }

        return $query->orderBy('created_at', 'desc')
            ->paginate($filters['per_page'] ?? 15);
    }

    public function getCalibrationContext(int $reviewId): array
    {
        $review = $this->getReviewById($reviewId);
        $cycleId = $review->cycle_id;

        $cycleReviews = PerformanceReview::with(['responses.section', 'reviewer.user'])
            ->where('cycle_id', $cycleId)
            ->whereNotNull('manager_assessment_submitted_at')
            ->get();

        $managerStats = [];
        foreach ($cycleReviews as $r) {
            $managerId = $r->reviewer_id;
            $managerName = $r->reviewer?->user?->name ?? 'Unknown';

            if (! isset($managerStats[$managerId])) {
                $managerStats[$managerId] = [
                    'manager_name' => $managerName,
                    'review_count' => 0,
                    'ratings' => [],
                ];
            }

            $managerStats[$managerId]['review_count']++;

            $avgRating = $r->responses->whereNotNull('manager_rating')->avg('manager_rating');
            if ($avgRating !== null) {
                $managerStats[$managerId]['ratings'][] = round($avgRating, 2);
            }
        }

        $result = [];
        foreach ($managerStats as $managerId => $stats) {
            $ratings = $stats['ratings'];
            $result[] = [
                'manager_id' => $managerId,
                'manager_name' => $stats['manager_name'],
                'review_count' => $stats['review_count'],
                'avg_rating' => count($ratings) > 0 ? round(array_sum($ratings) / count($ratings), 2) : null,
                'min_rating' => count($ratings) > 0 ? min($ratings) : null,
                'max_rating' => count($ratings) > 0 ? max($ratings) : null,
                'is_current_reviewer' => $managerId == $review->reviewer_id,
            ];
        }

        $allRatings = collect($result)->pluck('avg_rating')->filter()->values();

        return [
            'cycle_name' => $review->cycle->name,
            'total_reviews_in_cycle' => $cycleReviews->count(),
            'cycle_avg_rating' => $allRatings->isNotEmpty() ? round($allRatings->avg(), 2) : null,
            'manager_breakdown' => $result,
        ];
    }

    /**
     * Ambil data skor tiap karyawan dalam satu cycle untuk perhitungan TOPSIS.
     * Hanya mengambil review dengan status 'completed'.
     *
     * Kriteria TOPSIS (5):
     *   performance_score = avg(competency, KPI) * 20 → 0-100
     *   attendance_rate   = attendance quality score → 0-100
     *   goal_completion   = 80% completion rate + 20% on-time bonus → 0-100
     *   feedback_score    = positive feedback count
     *   tenure_factor     = months since hire_date, capped 60, scaled 0-100
     *
     * @return array Array of candidates dengan 5 nilai kriteria siap hitung TOPSIS
     */
    public function getEmployeeScoresForCycle(int $cycleId): array
    {
        // Eager-load responses with their section (including topsis_category)
        $reviewScores = PerformanceReview::with(['staffMember.user', 'staffMember.jobInformation.team', 'responses.section'])
            ->where('cycle_id', $cycleId)
            ->where('status', 'completed')
            ->get();

        if ($reviewScores->isEmpty()) {
            return [];
        }

        // Fetch all templates used in this cycle in one query to cache weights
        $templateIds = $reviewScores->pluck('review_template_id')->filter()->unique()->values()->all();
        $templateWeights = [];
        if (! empty($templateIds)) {
            $templateRows = DB::table('review_template_sections')
                ->whereIn('template_id', $templateIds)
                ->get(['template_id', 'section_id', 'weight']);

            foreach ($templateRows as $row) {
                $templateWeights[$row->template_id][$row->section_id] = $row->weight;
            }
        }

        // Pre-load section weights and categories (fallback)
        $sections = PerformanceReviewSection::where('is_active', true)->get()->keyBy('id');

        $cycle = PerformanceReviewCycle::findOrFail($cycleId);
        [$cycleStart, $cycleEnd] = $this->cycleWindow($cycle);

        $staffMemberIds = $reviewScores->pluck('staff_member_id')->unique()->values()->all();
        $reviewIds = $reviewScores->pluck('id')->all();

        // Batch positive feedback counts and derive normalization cap in one query
        $positiveFeedbackCounts = PerformanceFeedback::whereIn('staff_member_id', $staffMemberIds)
            ->where('feedback_type', 'positive')
            ->whereBetween('created_at', [$cycleStart, $cycleEnd])
            ->selectRaw('staff_member_id, COUNT(*) as cnt')
            ->groupBy('staff_member_id')
            ->pluck('cnt', 'staff_member_id');

        $feedbackNormCap = max(10, (int) ($positiveFeedbackCounts->max() ?? 10));

        // Batch goals for all candidates in one query
        $goalsByStaff = PerformanceGoal::whereIn('staff_member_id', $staffMemberIds)
            ->where(function ($q) use ($reviewIds, $cycleStart, $cycleEnd) {
                $q->whereIn('linked_review_id', $reviewIds)
                    ->orWhereBetween('created_at', [$cycleStart, $cycleEnd]);
            })
            ->get(['id', 'staff_member_id', 'linked_review_id', 'status', 'completed_at', 'due_date', 'created_at'])
            ->groupBy('staff_member_id');

        // Batch attendance status counts for all candidates in one query
        $attendanceCountsByStaff = Attendance::whereIn('staff_member_id', $staffMemberIds)
            ->whereBetween('date', [
                $cycle->start_date,
                $cycle->end_date,
            ])
            ->selectRaw('staff_member_id, status, COUNT(*) as cnt')
            ->groupBy('staff_member_id', 'status')
            ->get()
            ->groupBy('staff_member_id');

        $candidates = [];
        foreach ($reviewScores as $review) {
            $employeeId = $review->staff_member_id;
            $reviewTemplateId = $review->review_template_id;

            // C1 & C2: Calculate weighted averages per topsis_category
            $competencyWeightedSum = 0;
            $competencyTotalWeight = 0;
            $kpiWeightedSum = 0;
            $kpiTotalWeight = 0;

            foreach ($review->responses as $response) {
                $section = $response->section ?? $sections->get($response->section_id);
                if (! $section || ($section->topsis_category ?? 'kpi') === 'excluded') {
                    continue;
                }

                // Use template weight if available, otherwise fallback to global section weight
                $weight = (float) ($templateWeights[$reviewTemplateId][$section->id] ?? $section->weight);

                // For KPI sections: use calibrated (final_rating) if available, else manager_rating
                // For competency sections: use manager_rating (competency is not typically calibrated)
                if (($section->topsis_category ?? 'kpi') === 'kpi') {
                    $score = $response->final_rating !== null
                        ? (float) $response->final_rating
                        : (float) ($response->manager_rating ?? 0);
                    $kpiWeightedSum += $score * $weight;
                    $kpiTotalWeight += $weight;
                } else {
                    // competency
                    $score = (float) ($response->manager_rating ?? 0);
                    $competencyWeightedSum += $score * $weight;
                    $competencyTotalWeight += $weight;
                }
            }

            // C1: Competency Score (normalized to 1-5 scale)
            $c1CompetencyScore = $competencyTotalWeight > 0
                ? $competencyWeightedSum / $competencyTotalWeight
                : 0;

            // C2: KPI Score (normalized to 1-5 scale)
            $c2KpiScore = $kpiTotalWeight > 0
                ? $kpiWeightedSum / $kpiTotalWeight
                : 0;

            // C3 & C4: From batched performance_goals matching this review or cycle period
            $goals = ($goalsByStaff->get($employeeId) ?? collect())
                ->filter(function ($goal) use ($review, $cycleStart, $cycleEnd) {
                    return ($goal->linked_review_id !== null && (int) $goal->linked_review_id === (int) $review->id)
                        || ($goal->created_at && $goal->created_at->betweenIncluded($cycleStart, $cycleEnd));
                });

            $totalGoals = $goals->count();
            $completedGoals = $goals->where('status', 'completed')->count();
            $avgGoalCompletion = $totalGoals > 0 ? ($completedGoals / $totalGoals) * 100 : 0;

            // C4: On-time ratio (goals completed before or on due_date)
            $onTimeGoals = $goals->where('status', 'completed')
                ->filter(function ($g) {
                    return $g->completed_at && $g->due_date && $g->completed_at <= $g->due_date->copy()->endOfDay();
                })
                ->count();
            $goalCompletionRatio = $completedGoals > 0 ? ($onTimeGoals / $completedGoals) : 0;

            // C5: Positive feedback count within cycle period
            $positiveFeedbackCount = (int) ($positiveFeedbackCounts->get($employeeId) ?? 0);

            $attendanceBuckets = $attendanceCountsByStaff->get($employeeId) ?? collect();
            $attendanceQuality = 0.0;
            $totalAttendance = (int) $attendanceBuckets->sum('cnt');
            if ($totalAttendance > 0) {
                $attendancePoints = $attendanceBuckets->sum(function ($bucket) {
                    $weight = match ((string) $bucket->status) {
                        'present' => 1.0,
                        'late' => 0.7,
                        'half_day' => 0.5,
                        'sick_leave', 'annual_leave' => 0.8,
                        default => 0.0,
                    };

                    return $weight * (int) $bucket->cnt;
                });

                $attendanceQuality = ($attendancePoints / $totalAttendance) * 100;
            }

            // Tenure factor: months since hire_date, capped at 60 months, scaled 0-100
            $startDate = $review->staffMember->jobInformation?->start_date;
            $tenureFactor = 0.0;
            if ($startDate) {
                $tenureMonths = Carbon::parse($startDate)->diffInMonths(now());
                $tenureFactor = min($tenureMonths, 60) / 60 * 100;
            }

            // Merged C1+C2: performance_score = average of competency + KPI (1-5 scale) → 0-100
            $performanceScore = (($c1CompetencyScore + $c2KpiScore) / 2) * 20;

            // Merged C3+C4: goal_completion = 80% completion rate + 20% on-time bonus
            $goalCompletion = ($avgGoalCompletion * 0.8) + ($goalCompletionRatio * 100 * 0.2);

            $candidates[] = [
                'staff_member_id' => $employeeId,
                'employee_name' => $review->staffMember->full_name ?? 'Unknown',
                'department' => $review->staffMember->jobInformation->department ?? null,
                'team' => $review->staffMember->jobInformation->team->name ?? null,
                'review_id' => $review->id,
                'review_status' => $review->status,
                // Kriteria TOPSIS (5 criteria)
                'performance_score' => round((float) $performanceScore, 4),        // Merged C1+C2
                'attendance_rate' => round((float) $attendanceQuality, 4),          // C6 (renamed)
                'goal_completion' => round((float) $goalCompletion, 4),             // Merged C3+C4
                'feedback_score' => round(min($positiveFeedbackCount / $feedbackNormCap, 1.0) * 100, 4),  // C5: normalized 0-100
                'tenure_factor' => round((float) $tenureFactor, 4),                // NEW
            ];
        }

        return $candidates;
    }

    public function getActiveSections()
    {
        return PerformanceReviewSection::where('is_active', true)
            ->orderBy('order')
            ->get();
    }

    public function getTemplates()
    {
        return PerformanceReviewTemplate::withCount('sections')->get();
    }

    public function createTemplate(array $data, array $sections)
    {
        return DB::transaction(function () use ($data, $sections) {
            if (($data['is_default'] ?? false) === true) {
                PerformanceReviewTemplate::query()
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $template = PerformanceReviewTemplate::query()->create($data);

            foreach ($sections as $section) {
                $template->sections()->attach($section['id'], ['weight' => $section['weight']]);
            }

            return $template->load('sections');
        });
    }

    public function getTemplateById(int $id)
    {
        return PerformanceReviewTemplate::with('sections')->findOrFail($id);
    }

    public function updateTemplate(int $id, array $data, ?array $sections = null)
    {
        $template = PerformanceReviewTemplate::query()->findOrFail($id);

        return DB::transaction(function () use ($template, $data, $sections) {
            if (($data['is_default'] ?? false) === true) {
                PerformanceReviewTemplate::query()
                    ->where('id', '!=', $template->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $template->update($data);

            if ($sections !== null) {
                $syncData = [];
                foreach ($sections as $section) {
                    $syncData[$section['id']] = ['weight' => $section['weight']];
                }
                $template->sections()->sync($syncData);
            }

            return $template->load('sections');
        });
    }

    public function deleteTemplate(int $id): bool
    {
        $template = PerformanceReviewTemplate::query()->findOrFail($id);

        if ($template->performanceReviews()->exists()) {
            throw new \RuntimeException('Cannot delete template that is already used in reviews');
        }

        return (bool) $template->delete();
    }

    public function getOutcomeRules()
    {
        return PerformanceOutcomeRule::query()
            ->orderBy('min_rating')
            ->get();
    }

    public function createOutcomeRule(array $data)
    {
        return PerformanceOutcomeRule::query()->create($data);
    }

    public function getOutcomeRuleById(int $id)
    {
        return PerformanceOutcomeRule::query()->findOrFail($id);
    }

    public function updateOutcomeRule(int $id, array $data)
    {
        $rule = PerformanceOutcomeRule::query()->findOrFail($id);
        $rule->update($data);

        return $rule->fresh();
    }

    public function deleteOutcomeRule(int $id): bool
    {
        $rule = PerformanceOutcomeRule::query()->findOrFail($id);

        return (bool) $rule->delete();
    }
}
