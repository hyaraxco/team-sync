<?php

namespace App\Repositories;

use App\DTOs\LeaveRequestDto;
use App\Interfaces\AttendanceRepositoryInterface;
use App\Interfaces\DashboardRepositoryInterface;
use App\Interfaces\LeaveRequestRepositoryInterface;
use App\Models\AttendancePeriod;
use App\Models\JobInformation;
use App\Models\LeaveRequest;
use App\Models\PayrollAdjustment;
use App\Models\PayrollDetail;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Services\Attendance\AttendancePeriodService;
use App\Services\Attendance\LeaveEntitlementValidator;
use App\Services\EmailService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class LeaveRequestRepository implements LeaveRequestRepositoryInterface
{
    public function __construct(
        private EmailService $emailService,
        private AttendancePeriodService $attendancePeriodService,
        private LeaveEntitlementValidator $leaveEntitlementValidator
    ) {}

    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute
    ) {
        $query = LeaveRequest::with(['staffMember.user', 'approver.user'])
            ->where(function ($query) use ($search) {
                if ($search) {
                    $query->search($search);
                }
            })
            ->orderBy('created_at', 'desc');

        $manageableEmployeeIds = $this->getManageableEmployeeIdsForManager();
        if (is_array($manageableEmployeeIds)) {
            if (empty($manageableEmployeeIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('staff_member_id', $manageableEmployeeIds);
            }
        }

        if ($limit) {
            $query->take($limit);
        }

        if ($execute) {
            return $query->get();
        }

        return $query;
    }

    public function getAllPaginated(
        ?string $search,
        int $rowPerPage,
        ?string $status = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ) {
        $query = $this->getAll(
            $search,
            null,
            false
        );

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        if ($dateFrom !== null && $dateFrom !== '') {
            $query->where('start_date', '>=', $dateFrom);
        }

        if ($dateTo !== null && $dateTo !== '') {
            $query->where('start_date', '<=', $dateTo);
        }

        return $query->paginate($rowPerPage);
    }

    public function getById(
        string $id
    ) {
        $leaveRequest = LeaveRequest::with(['staffMember.user', 'approver.user'])
            ->findOrFail($id);

        $this->authorizeManagerScope($leaveRequest);

        return $leaveRequest;
    }

    public function getMyLeaveRequests()
    {
        $profileId = Auth::user()->staffMemberProfile?->getKey();

        if (! $profileId) {
            return collect();
        }

        return LeaveRequest::with(['staffMember.user', 'approver.user'])
            ->where('staff_member_id', $profileId)
            ->whereDate('created_at', '>=', now()->subDays(6)->startOfDay())
            ->whereDate('created_at', '<=', now()->endOfDay())
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function store(array $data)
    {
        return DB::transaction(function () use ($data) {
            // Lock a guaranteed row so concurrent requests for this employee serialize even when no leave rows match.
            StaffMemberProfile::whereKey($data['staff_member_id'])->lockForUpdate()->firstOrFail();

            $startDate = Carbon::parse($data['start_date']);
            $endDate = Carbon::parse($data['end_date']);

            // Check for overlapping leave requests
            $overlap = LeaveRequest::where('staff_member_id', $data['staff_member_id'])
                ->whereIn('status', ['pending', 'approved'])
                ->where(function ($query) use ($startDate, $endDate) {
                    $query->whereBetween('start_date', [$startDate, $endDate])
                        ->orWhereBetween('end_date', [$startDate, $endDate])
                        ->orWhere(function ($q) use ($startDate, $endDate) {
                            $q->where('start_date', '<=', $startDate)
                                ->where('end_date', '>=', $endDate);
                        });
                })
                ->exists();

            if ($overlap) {
                throw new \Exception('There is an overlapping leave request for this period.');
            }

            $cursor = $startDate->copy()->startOfDay();
            while ($cursor->lessThanOrEqualTo($endDate)) {
                if (! $this->attendancePeriodService->canSubmitCorrection($cursor)) {
                    throw new \Exception(sprintf(
                        'Leave request cannot be submitted for %s because the attendance period is no longer open.',
                        $cursor->toDateString()
                    ));
                }

                $cursor->addDay();
            }

            $data['total_days'] = $startDate->diffInDays($endDate) + 1;
            $data['status'] = 'pending';

            $leaveRequestDto = LeaveRequestDto::fromArray($data);
            $leaveRequest = new LeaveRequest($leaveRequestDto->toArray());
            $this->ensureEntitlementIsValidForSubmission($leaveRequest);
            $leaveRequest = LeaveRequest::create($leaveRequestDto->toArray());

            DB::afterCommit(function () use ($leaveRequest) {
                $this->emailService->sendLeaveRequestCreatedNotification($leaveRequest);
            });

            $this->clearStatisticsCache((int) $leaveRequest->staff_member_id);

            return $leaveRequest;
        });
    }

    /**
     * Approve a pending leave request.
     *
     * Authorization: Calls getById() which internally invokes authorizeManagerScope(),
     * ensuring managers can only approve/reject leave requests from their direct reports.
     * Non-manager roles (HR, superadmin) bypass the scope check via the early return
     * in authorizeManagerScope() when getManageableEmployeeIdsForManager() returns null.
     */
    public function approve(string $id)
    {
        return DB::transaction(function () use ($id) {
            $leaveRequest = $this->getById($id);

            $approverProfileId = Auth::user()->staffMemberProfile?->getKey();
            if (! $approverProfileId) {
                throw new \Exception('Your user account is not linked to a staff profile. Approval failed.');
            }

            $this->ensurePending($leaveRequest);
            $this->ensureNotSelfApproval($leaveRequest, (int) $approverProfileId);
            $this->ensureEntitlementIsValid($leaveRequest);

            $data = [
                'status' => 'approved',
                'approved_by' => $approverProfileId,
            ];

            $leaveRequestDto = LeaveRequestDto::fromArrayForUpdate($data, $leaveRequest);
            $leaveRequest->update($leaveRequestDto->toArray());

            DB::afterCommit(function () use ($leaveRequest) {
                $this->emailService->sendLeaveRequestApprovedNotification($leaveRequest);
            });

            $this->clearStatisticsCache((int) $leaveRequest->staff_member_id);

            return $leaveRequest;
        });
    }

    /**
     * Reject a pending leave request.
     *
     * Authorization: Calls getById() which internally invokes authorizeManagerScope(),
     * ensuring managers can only approve/reject leave requests from their direct reports.
     * Non-manager roles (HR, superadmin) bypass the scope check via the early return
     * in authorizeManagerScope() when getManageableEmployeeIdsForManager() returns null.
     */
    public function reject(string $id)
    {
        return DB::transaction(function () use ($id) {
            $leaveRequest = $this->getById($id);

            $approverProfileId = Auth::user()->staffMemberProfile?->getKey();
            if (! $approverProfileId) {
                throw new \Exception('Your user account is not linked to a staff profile. Rejection failed.');
            }

            $this->ensurePending($leaveRequest);
            $this->ensureNotSelfApproval($leaveRequest, (int) $approverProfileId);

            $data = [
                'status' => 'rejected',
                'approved_by' => $approverProfileId,
            ];

            $leaveRequestDto = LeaveRequestDto::fromArrayForUpdate($data, $leaveRequest);
            $leaveRequest->update($leaveRequestDto->toArray());

            DB::afterCommit(function () use ($leaveRequest) {
                $this->emailService->sendLeaveRequestRejectedNotification($leaveRequest);
            });

            $this->clearStatisticsCache((int) $leaveRequest->staff_member_id);

            return $leaveRequest;
        });
    }

    /**
     * Bulk approve or reject multiple leave requests.
     *
     * Authorization: Calls authorizeManagerScope() for each leave request individually,
     * ensuring managers can only approve/reject leave requests from their direct reports.
     * Non-manager roles (HR, superadmin) bypass the scope check via the early return
     * in authorizeManagerScope() when getManageableEmployeeIdsForManager() returns null.
     */
    public function bulkAction(array $ids, string $action)
    {
        return DB::transaction(function () use ($ids, $action) {
            $approverProfileId = Auth::user()->staffMemberProfile?->getKey();
            if (! $approverProfileId) {
                throw new \Exception('Your user account is not linked to a staff profile. Bulk action failed.');
            }

            $leaveRequestsById = LeaveRequest::with(['staffMember.user', 'approver.user'])
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $succeeded = [];
            $failed = [];

            foreach ($ids as $id) {
                try {
                    $leaveRequest = $leaveRequestsById->get($id);

                    if (! $leaveRequest) {
                        $failed[] = ['id' => $id, 'reason' => 'Leave Request Not Found'];

                        continue;
                    }

                    $this->authorizeManagerScope($leaveRequest);
                    $this->ensurePending($leaveRequest);
                    $this->ensureNotSelfApproval($leaveRequest, (int) $approverProfileId);

                    $isApproveAction = $action === 'approve';

                    if ($isApproveAction) {
                        $this->ensureEntitlementIsValid($leaveRequest);
                    }

                    $data = [
                        'status' => $isApproveAction ? 'approved' : 'rejected',
                        'approved_by' => $approverProfileId,
                    ];

                    $leaveRequestDto = LeaveRequestDto::fromArrayForUpdate($data, $leaveRequest);
                    $leaveRequest->update($leaveRequestDto->toArray());

                    $updatedLeaveRequest = $leaveRequest->fresh(['staffMember.user', 'approver.user']);
                    $succeeded[] = $updatedLeaveRequest;

                    DB::afterCommit(function () use ($updatedLeaveRequest, $action) {
                        if ($action === 'approve') {
                            $this->emailService->sendLeaveRequestApprovedNotification($updatedLeaveRequest);

                            return;
                        }

                        $this->emailService->sendLeaveRequestRejectedNotification($updatedLeaveRequest);
                    });
                } catch (\Throwable $e) {
                    $failed[] = ['id' => $id, 'reason' => $e->getMessage()];
                }
            }

            if (! empty($succeeded)) {
                app(AttendanceRepositoryInterface::class)->clearAttendanceCache();
                $dashboardRepository = app(DashboardRepositoryInterface::class);
                foreach (collect($succeeded)->pluck('staff_member_id')->unique() as $employeeId) {
                    $dashboardRepository->clearDashboardCache((int) $employeeId);
                }
            }

            return ['succeeded' => collect($succeeded), 'failed' => $failed];
        });
    }

    /**
     * Upload proof document for a leave request.
     *
     * Currently only sick_leave supports proof upload. This is a known limitation:
     * the PRD specifies "Leave proof upload and review" generically, but the
     * implementation restricts it to sick leave because medical documentation
     * (e.g. doctor's note) is the primary use case. Other leave types (annual_leave,
     * personal_leave, etc.) do not currently require or support proof attachments.
     *
     * @throws \Exception If the leave type is not sick_leave
     * @throws \Exception If the leave request has been rejected
     * @throws \Exception If the requesting user is not authorized to upload proof
     */
    public function uploadProof(string $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $leaveRequest = LeaveRequest::query()->findOrFail($id);

            $this->authorizeProofUpload($leaveRequest);

            // Restrict proof upload to sick leave only.
            // See method PHPDoc for rationale behind this limitation.
            $leaveType = (string) ($leaveRequest->leave_type->value ?? $leaveRequest->leave_type);
            if ($leaveType !== 'sick_leave') {
                throw new \Exception('Proof upload is only supported for sick leave requests.');
            }

            if ($leaveRequest->status === 'rejected') {
                throw new \Exception('Proof cannot be uploaded for rejected leave requests.');
            }

            /** @var UploadedFile $file */
            $file = $data['proof_file'];

            if ($leaveRequest->proof_file_path && Storage::disk('public')->exists($leaveRequest->proof_file_path)) {
                Storage::disk('public')->delete($leaveRequest->proof_file_path);
            }

            $storedPath = $file->store('leave-proofs', 'public');

            $leaveRequest->update([
                'proof_file_path' => $storedPath,
                'proof_file_name' => $file->getClientOriginalName(),
                'proof_mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
                'proof_size_kb' => (int) ceil(((int) $file->getSize()) / 1024),
                'proof_uploaded_at' => now(),
                'proof_review_status' => null,
                'proof_reviewed_by' => null,
                'proof_reviewed_at' => null,
                'proof_review_notes' => null,
            ]);

            $updatedLeaveRequest = $leaveRequest->fresh(['staffMember.user', 'approver.user', 'proofReviewedBy.user']);

            DB::afterCommit(function () use ($updatedLeaveRequest) {
                $this->emailService->sendLeaveProofUploadedNotification($updatedLeaveRequest, Auth::id());
            });

            $this->clearStatisticsCache((int) $updatedLeaveRequest->staff_member_id);

            return $updatedLeaveRequest;
        });
    }

    public function reviewProof(string $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $leaveRequest = $this->getById($id);
            $reviewStatus = $data['proof_review_status'];
            $leaveType = (string) ($leaveRequest->leave_type->value ?? $leaveRequest->leave_type);

            if ($leaveType !== 'sick_leave') {
                throw new \Exception('Proof review is only supported for sick leave requests.');
            }

            if ($leaveRequest->status !== 'approved') {
                throw new \Exception('Sick proof can only be reviewed after leave request approval.');
            }

            if (($leaveRequest->proof_review_status ?? null) === 'approved' && $reviewStatus === 'rejected') {
                throw new \Exception('Approved sick proof cannot be changed to rejected.');
            }

            if ($reviewStatus === 'approved' && ! $this->hasProofAttachment($leaveRequest)) {
                throw new \Exception('Proof attachment is incomplete and cannot be approved.');
            }

            $leaveRequest->update([
                'proof_review_status' => $reviewStatus,
                'proof_reviewed_by' => Auth::user()?->staffMemberProfile?->getKey(),
                'proof_reviewed_at' => now(),
                'proof_review_notes' => $data['proof_review_notes'] ?? null,
            ]);

            if ($reviewStatus === 'approved') {
                $this->createPostLockAdjustmentsForApprovedSickProof($leaveRequest->fresh());
            }

            $updatedLeaveRequest = $leaveRequest->fresh(['staffMember.user', 'approver.user', 'proofReviewedBy.user']);

            DB::afterCommit(function () use ($updatedLeaveRequest) {
                $this->emailService->sendLeaveProofReviewedNotification($updatedLeaveRequest, Auth::id());
            });

            $this->clearStatisticsCache((int) $updatedLeaveRequest->staff_member_id);

            return $updatedLeaveRequest;
        });
    }

    private function getManageableEmployeeIdsForManager(): ?array
    {
        /** @var User|null $user */
        $user = Auth::user();
        if (! $user || ! $user->hasRole('manager')) {
            return null;
        }

        $leadTeamIds = Team::where('team_lead_id', $user->id)
            ->pluck('id')
            ->toArray();

        if (empty($leadTeamIds)) {
            return [];
        }

        $fromTeamMembers = TeamMember::whereIn('team_id', $leadTeamIds)
            ->whereNull('left_at')
            ->pluck('staff_member_id')
            ->toArray();

        $fromJobInformation = JobInformation::whereIn('team_id', $leadTeamIds)
            ->pluck('staff_member_id')
            ->toArray();

        return array_values(array_unique(array_merge($fromTeamMembers, $fromJobInformation)));
    }

    private function authorizeManagerScope(LeaveRequest $leaveRequest): void
    {
        $manageableEmployeeIds = $this->getManageableEmployeeIdsForManager();
        if (! is_array($manageableEmployeeIds)) {
            return;
        }

        if (! in_array($leaveRequest->staff_member_id, $manageableEmployeeIds, true)) {
            throw new AuthorizationException('You can only access leave requests from your direct reports.');
        }
    }

    private function authorizeProofUpload(LeaveRequest $leaveRequest): void
    {
        $staffMemberProfileId = Auth::user()?->staffMemberProfile?->getKey();

        if (! $staffMemberProfileId || $leaveRequest->staff_member_id !== $staffMemberProfileId) {
            throw new AuthorizationException('You can only upload proof for your own leave requests.');
        }
    }

    private function hasProofAttachment(LeaveRequest $leaveRequest): bool
    {
        return filled($leaveRequest->proof_file_path)
            && filled($leaveRequest->proof_file_name)
            && filled($leaveRequest->proof_mime_type)
            && ! is_null($leaveRequest->proof_size_kb)
            && ! is_null($leaveRequest->proof_uploaded_at);
    }

    private function createPostLockAdjustmentsForApprovedSickProof(LeaveRequest $leaveRequest): void
    {
        DB::transaction(function () use ($leaveRequest) {
            $lockedSourcePeriodDayCounts = $this->collectLockedSourcePeriodDayCounts($leaveRequest);

            if (empty($lockedSourcePeriodDayCounts)) {
                return;
            }

            foreach ($lockedSourcePeriodDayCounts as $sourcePeriodId => $daysDelta) {
                // Lock source period row to serialize concurrent proof reviews for the same payroll window.
                $sourcePeriod = AttendancePeriod::query()
                    ->whereKey($sourcePeriodId)
                    ->lockForUpdate()
                    ->first();

                if (! $sourcePeriod) {
                    continue;
                }

                $targetPeriod = $this->resolveNextAdjustableTargetPeriod($sourcePeriod);

                $dailyRate = (float) PayrollDetail::query()
                    ->where('staff_member_id', $leaveRequest->staff_member_id)
                    ->whereHas('payroll', function ($query) use ($sourcePeriodId) {
                        $query->where('attendance_period_id', $sourcePeriodId);
                    })
                    ->orderByDesc('id')
                    ->value('daily_rate');

                $daysDeltaValue = round((float) $daysDelta, 2);
                $amountDelta = round($dailyRate * $daysDeltaValue, 2);

                $existingAdjustment = PayrollAdjustment::query()
                    ->where('staff_member_id', $leaveRequest->staff_member_id)
                    ->where('source_period_id', $sourcePeriodId)
                    ->where('target_period_id', $targetPeriod->id)
                    ->where('source_reference_type', 'leave_request')
                    ->where('source_reference_id', $leaveRequest->id)
                    ->where('adjustment_kind', PayrollAdjustment::KIND_ABSENCE_CORRECTION_CREDIT)
                    ->lockForUpdate()
                    ->first();

                if ($existingAdjustment && $existingAdjustment->status === PayrollAdjustment::STATUS_APPLIED) {
                    continue;
                }

                if ($existingAdjustment) {
                    $existingAdjustment->update([
                        'days_delta' => $daysDeltaValue,
                        'amount_delta' => $amountDelta,
                        'reason' => sprintf('Post-lock sick proof approved for leave request #%d.', $leaveRequest->id),
                        'status' => PayrollAdjustment::STATUS_APPROVED,
                    ]);

                    continue;
                }

                PayrollAdjustment::query()->create([
                    'staff_member_id' => $leaveRequest->staff_member_id,
                    'source_period_id' => $sourcePeriodId,
                    'target_period_id' => $targetPeriod->id,
                    'source_reference_type' => 'leave_request',
                    'source_reference_id' => $leaveRequest->id,
                    'adjustment_kind' => PayrollAdjustment::KIND_ABSENCE_CORRECTION_CREDIT,
                    'days_delta' => $daysDeltaValue,
                    'amount_delta' => $amountDelta,
                    'reason' => sprintf('Post-lock sick proof approved for leave request #%d.', $leaveRequest->id),
                    'status' => PayrollAdjustment::STATUS_APPROVED,
                ]);
            }
        });
    }

    private function ensurePending(LeaveRequest $leaveRequest): void
    {
        if ($this->leaveStatusValue($leaveRequest) !== 'pending') {
            throw new \Exception('Only pending leave requests can be approved or rejected.');
        }
    }

    /**
     * Enforce separation of duties: an approver cannot approve/reject their
     * own leave request, regardless of role (manager, HR, or superadmin).
     */
    private function ensureNotSelfApproval(LeaveRequest $leaveRequest, int $approverProfileId): void
    {
        if ((int) $leaveRequest->staff_member_id === $approverProfileId) {
            throw new AuthorizationException('You cannot approve or reject your own leave request.');
        }
    }

    private function ensureEntitlementIsValid(LeaveRequest $leaveRequest): void
    {
        $result = $this->leaveEntitlementValidator->validate($leaveRequest->loadMissing('staffMember.jobInformation'));

        if (! ($result['valid'] ?? false)) {
            $errors = implode(', ', $result['errors'] ?? ['leave_entitlement_invalid']);
            throw new \Exception("Leave request cannot be approved: {$errors}.");
        }
    }

    /**
     * Validate entitlement/quota at submission time.
     *
     * Reuses the same LeaveEntitlementValidator but filters out proof-related
     * errors since sick-leave proof is uploaded separately after the request is
     * created.
     */
    private function ensureEntitlementIsValidForSubmission(LeaveRequest $leaveRequest): void
    {
        $result = $this->leaveEntitlementValidator->validate($leaveRequest->loadMissing('staffMember.jobInformation'));

        if ($result['valid'] ?? false) {
            return;
        }

        $proofErrors = [
            'sick_leave_proof_required',
            'sick_leave_proof_not_approved',
            'sick_leave_invalid_mime_type',
            'sick_leave_attachment_too_large',
        ];

        $submissionErrors = array_values(array_diff($result['errors'] ?? [], $proofErrors));

        if (! empty($submissionErrors)) {
            $errors = implode(', ', $submissionErrors);
            throw new \Exception("Leave request cannot be submitted: {$errors}.");
        }
    }

    private function leaveStatusValue(LeaveRequest $leaveRequest): string
    {
        return is_object($leaveRequest->status) && property_exists($leaveRequest->status, 'value')
            ? (string) $leaveRequest->status->value
            : (string) $leaveRequest->status;
    }

    private function resolveNextAdjustableTargetPeriod(AttendancePeriod $sourcePeriod): AttendancePeriod
    {
        $targetMonth = Carbon::parse((string) $sourcePeriod->start_date)
            ->startOfMonth()
            ->addMonthNoOverflow();

        // Skip locked periods so newly approved post-lock adjustments are never parked
        // on already finalized payroll windows.
        for ($attempt = 0; $attempt < 24; $attempt++) {
            $targetPeriod = $this->attendancePeriodService->ensurePeriodForMonth($targetMonth);

            if (! $targetPeriod->isLocked()) {
                return $targetPeriod;
            }

            $targetMonth = $targetMonth->copy()->addMonthNoOverflow();
        }

        return $this->attendancePeriodService->ensurePeriodForMonth($targetMonth);
    }

    private function collectLockedSourcePeriodDayCounts(LeaveRequest $leaveRequest): array
    {
        $start = Carbon::parse($leaveRequest->start_date)->startOfDay();
        $end = Carbon::parse($leaveRequest->end_date)->startOfDay();
        $periodDays = [];

        $cursor = $start->copy();
        while ($cursor->lessThanOrEqualTo($end)) {
            $period = $this->attendancePeriodService->periodForDate($cursor);

            if ($period && $period->isLocked()) {
                $periodDays[$period->id] = ($periodDays[$period->id] ?? 0) + 1;
            }

            $cursor->addDay();
        }

        return $periodDays;
    }

    public function getCalendarData(string $month)
    {
        $startOfMonth = Carbon::parse($month)->startOfMonth();
        $endOfMonth = Carbon::parse($month)->endOfMonth();

        $query = LeaveRequest::with(['staffMember.user'])
            ->where(function ($query) use ($startOfMonth, $endOfMonth) {
                $query->where('start_date', '<=', $endOfMonth)
                    ->where('end_date', '>=', $startOfMonth);
            })
            ->where('status', 'approved');

        $manageableEmployeeIds = $this->getManageableEmployeeIdsForManager();
        if (is_array($manageableEmployeeIds)) {
            if (empty($manageableEmployeeIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('staff_member_id', $manageableEmployeeIds);
            }
        }

        return $query->get();
    }

    private function clearStatisticsCache(?int $employeeId = null): void
    {
        app(AttendanceRepositoryInterface::class)->clearAttendanceCache();
        app(DashboardRepositoryInterface::class)->clearDashboardCache($employeeId);
    }
}
