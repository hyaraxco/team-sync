<?php

namespace App\Repositories;

use App\Constants\CacheConstants;
use App\Enums\PayrollStatus;
use App\Exceptions\ConcurrentModificationException;
use App\Exceptions\PayrollAlreadyPaidException;
use App\Exceptions\PayrollReconciliationBlockedException;
use App\Exceptions\PayrollStateException;
use App\Interfaces\PayrollRepositoryInterface;
use App\Models\Attendance;
use App\Models\AttendancePeriod;
use App\Models\BpjsRate;
use App\Models\Company;
use App\Models\OvertimeRecord;
use App\Models\Payroll;
use App\Models\PayrollActivityLog;
use App\Models\PayrollAdjustment;
use App\Models\PayrollApproval;
use App\Models\PayrollApprovalPolicy;
use App\Models\PayrollDetail;
use App\Models\PayrollNotificationDelivery;
use App\Models\PayrollSetting;
use App\Models\PayrollSettingVersion;
use App\Models\StaffMemberProfile;
use App\Models\User;
use App\Notifications\PayrollCorrected;
use App\Services\Attendance\AttendanceClassifier;
use App\Services\Attendance\AttendancePeriodService;
use App\Services\EmailService;
use App\Services\Payroll\OvertimeCalculationService;
use App\Services\Payroll\PayrollAnalyticsService;
use App\Services\Payroll\PayrollApprovalService;
use App\Services\Payroll\PayrollNotificationService;
use App\Services\Payroll\PayrollReadinessService;
use App\Services\Payroll\PayrollReconciliationService;
use App\Services\Payroll\PayrollReportService;
use App\Services\Payroll\PayrollTaxIntegrationService;
use App\Services\PayrollActivityLogger;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PayrollRepository implements PayrollRepositoryInterface
{
    private const DEDUCTION_WARNING_RATIO = 0.5;

    private const MAX_CORRECTION_COUNT = 3;

    protected EmailService $emailService;

    protected PayrollActivityLogger $activityLogger;

    protected AttendanceClassifier $attendanceClassifier;

    protected AttendancePeriodService $attendancePeriodService;

    protected OvertimeCalculationService $overtimeCalculationService;

    public function __construct(
        EmailService $emailService,
        PayrollActivityLogger $activityLogger,
        AttendanceClassifier $attendanceClassifier,
        AttendancePeriodService $attendancePeriodService,
        OvertimeCalculationService $overtimeCalculationService,
        private readonly PayrollTaxIntegrationService $taxIntegration,
        private readonly PayrollApprovalService $approvalService,
        private readonly PayrollReadinessService $readinessService,
        private readonly PayrollReconciliationService $reconciliationService,
        private readonly PayrollNotificationService $notificationService,
        private readonly PayrollAnalyticsService $analyticsService,
        private readonly PayrollReportService $reportService,
    ) {
        $this->emailService = $emailService;
        $this->activityLogger = $activityLogger;
        $this->attendanceClassifier = $attendanceClassifier;
        $this->attendancePeriodService = $attendancePeriodService;
        $this->overtimeCalculationService = $overtimeCalculationService;
    }

    public function getAll(
        ?string $search,
        ?int $limit,
        bool $execute
    ): Builder|QueryBuilder|Collection {
        $query = Payroll::with(['payrollDetails', 'payrollSettingVersion'])
            ->when($search, function ($query) use ($search) {
                $query->whereHas('payrollDetails.staffMember', function ($q) use ($search) {
                    $q->whereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('name', 'like', '%'.$search.'%');
                    })
                        ->orWhere('code', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('salary_month', 'desc');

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
        int $rowPerPage
    ): LengthAwarePaginator {
        $query = $this->getAll(
            $search,
            null,
            false
        );

        return $query->paginate($rowPerPage);
    }

    public function getById(string $id): Payroll
    {
        return Payroll::withCount('payrollDetails')
            ->with(['payrollSettingVersion.updatedBy'])
            ->findOrFail($id);
    }

    public function findById(string $id): Payroll
    {
        return Payroll::findOrFail($id);
    }

    public function findByIdWithDetails(string $id): Payroll
    {
        $payroll = Payroll::query()
            ->with([
                'payrollDetails.staffMember.user',
                'payrollDetails.staffMember.jobInformation.team',
                'payrollSettingVersion',
            ])
            ->findOrFail($id);

        // Manually load period-filtered applied adjustments to avoid pulling
        // adjustments from unrelated payroll periods for the same employee.
        $this->loadAppliedAdjustmentsForDetails($payroll->payrollDetails, $payroll);

        return $payroll;
    }

    public function getPayrollDetailsPaginated(string $payrollId, int $perPage = 50): LengthAwarePaginator
    {
        // Verify payroll exists
        $payroll = Payroll::findOrFail($payrollId);

        // Get paginated details with optimized eager loading
        $paginated = PayrollDetail::with([
            'staffMember.user',
            'staffMember.jobInformation.team',
            'staffMember.bankInformation',
            'payroll',
        ])
            ->where('payroll_id', $payrollId)
            ->orderBy('final_salary', 'desc') // Highest salary first
            ->paginate($perPage);

        $this->loadAppliedAdjustmentsForDetails($paginated->getCollection(), $payroll);

        return $paginated;
    }

    /**
     * Load period-filtered applied adjustments onto a collection of PayrollDetail models.
     *
     * This avoids the bug where the base relationship loads ALL adjustments for an
     * employee regardless of the payroll period, causing adjustments to appear on
     * the wrong payslip when an employee has multiple payroll details across months.
     */
    private function loadAppliedAdjustmentsForDetails($details, Payroll $payroll): void
    {
        $employeeIds = $details
            ->pluck('staff_member_id')
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $appliedAdjustmentsByEmployee = collect();

        if (! empty($employeeIds) && $payroll->attendance_period_id) {
            $appliedAdjustmentsByEmployee = PayrollAdjustment::query()
                ->where('target_period_id', $payroll->attendance_period_id)
                ->whereIn('staff_member_id', $employeeIds)
                ->where('status', PayrollAdjustment::STATUS_APPLIED)
                ->orderBy('id')
                ->get()
                ->groupBy('staff_member_id');
        }

        $details->each(function (PayrollDetail $detail) use ($appliedAdjustmentsByEmployee) {
            $detail->setRelation(
                'appliedAdjustments',
                $appliedAdjustmentsByEmployee->get((int) $detail->staff_member_id, collect())
            );
        });
    }

    /**
     * Batch size for processing employees during payroll generation.
     * Smaller than PAYROLL_BULK_INSERT_CHUNK_SIZE to limit memory during calculation.
     */
    private const PAYROLL_PROCESSING_BATCH_SIZE = 100;

    /**
     * Tenant that owns the payroll: the initiating user's company when known,
     * otherwise the install's company. Null means unknown.
     */
    private function resolveCompanyId(?int $actorId = null): ?int
    {
        $userId = $actorId ?? Auth::id();
        $companyId = $userId ? User::query()->whereKey($userId)->value('company_id') : null;

        return $companyId !== null ? (int) $companyId : $this->soleCompanyId();
    }

    /**
     * The install's company, only when there is exactly one. With several,
     * picking the first row would write payroll into the wrong tenant.
     */
    private function soleCompanyId(): ?int
    {
        return Company::query()->count() > 1 ? null : Company::current()?->id;
    }

    public function generatePayroll(string $salaryMonth, ?int $actorId = null, ?int $companyId = null): Payroll
    {
        return $this->taxIntegration->transaction(function () use ($salaryMonth, $actorId, $companyId) {
            $month = Carbon::parse($salaryMonth)->startOfMonth();
            $companyId ??= $this->resolveCompanyId($actorId);

            if ($companyId === null && Company::query()->count() > 1) {
                throw new \Exception('Cannot tell which company this payroll belongs to. Generate it as a user assigned to a company.');
            }

            $readiness = $this->readinessService->getGenerateReadiness($month->format('Y-m'), $companyId);

            if (! $readiness['can_generate']) {
                throw new \Exception($readiness['message']);
            }

            $settings = PayrollSetting::current();
            $settingsVersion = $settings->resolveActiveVersion($actorId);
            $attendancePeriod = $this->attendancePeriodService->ensurePeriodForMonth(
                $month,
                (int) $settingsVersion->attendance_cutoff_day
            );

            try {
                $payroll = Payroll::create([
                    'company_id' => $companyId,
                    'salary_month' => $month->format('Y-m-d'),
                    'attendance_period_id' => $attendancePeriod->id,
                    'payroll_setting_version_id' => $settingsVersion->id,
                    'status' => PayrollStatus::PROCESSING,
                    'processed_count' => 0,
                ]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                    throw new \Exception('Payroll for this month is already being generated by another process.');
                }
                throw $e;
            }

            $staffMemberIds = $readiness['meta']['staff_member_ids_with_attendance'] ?? [];
            $startOfMonth = $month->copy()->startOfMonth();
            $endOfMonth = $month->copy()->endOfMonth();
            $workingDays = $this->resolveWorkingDays($settingsVersion, $startOfMonth, $endOfMonth);
            $deductionRate = (float) $settingsVersion->absent_deduction_rate;

            $totalProcessed = 0;

            // Process employees in batches to limit memory usage
            $staffMemberIdChunks = array_chunk($staffMemberIds, self::PAYROLL_PROCESSING_BATCH_SIZE);

            foreach ($staffMemberIdChunks as $batchIds) {
                $batchEmployees = StaffMemberProfile::with(['jobInformation', 'user'])
                    ->whereIn('id', $batchIds)
                    ->whereHas('jobInformation', function ($query) {
                        $query->where('status', 'active');
                    })
                    ->get();

                $payrollDetails = [];

                foreach ($batchEmployees as $employee) {
                    $payrollDetails[] = $this->buildPayrollDetailRow(
                        $employee,
                        $payroll,
                        $settingsVersion,
                        $startOfMonth,
                        $endOfMonth,
                        $workingDays,
                        $deductionRate
                    );
                }

                // Bulk insert this batch
                if (! empty($payrollDetails)) {
                    foreach (array_chunk($payrollDetails, CacheConstants::PAYROLL_BULK_INSERT_CHUNK_SIZE) as $chunk) {
                        DB::table('payroll_details')->insert($chunk);
                    }
                    $totalProcessed += count($payrollDetails);

                    // Update progress on the payroll record
                    $payroll->updateQuietly(['processed_count' => $totalProcessed]);
                }

                // Free memory from this batch
                unset($batchEmployees, $payrollDetails);
            }

            unset($staffMemberIdChunks);

            $appliedAdjustmentsCount = $this->applyApprovedAdjustmentsToPayroll(
                $payroll,
                $attendancePeriod
            );

            $this->taxIntegration->refreshPayroll($payroll);
            Attendance::query()
                ->whereDate('date', '>=', $startOfMonth->toDateString())
                ->whereDate('date', '<=', $endOfMonth->toDateString())
                ->update([
                    'attendance_period_id' => $attendancePeriod->id,
                ]);

            $payroll->update(['status' => PayrollStatus::PENDING]);
            $this->attendancePeriodService->lockPeriod($attendancePeriod);

            $this->activityLogger->log(
                $payroll->id,
                'generated',
                'Payroll draft generated',
                'Payroll draft was generated from validated attendance data.',
                $actorId,
                [
                    'salary_month' => $month->format('Y-m'),
                    'employee_count' => $totalProcessed,
                    'applied_adjustments_count' => $appliedAdjustmentsCount,
                    'settings_version_id' => (int) $settingsVersion->id,
                    'settings_version_number' => (int) $settingsVersion->version_number,
                    'settings_snapshot' => [
                        'payday_day' => (int) $settingsVersion->payday_day,
                        'attendance_cutoff_day' => (int) $settingsVersion->attendance_cutoff_day,
                        'working_days_mode' => (string) $settingsVersion->working_days_mode,
                        'default_working_days' => (int) $settingsVersion->default_working_days,
                        'absent_deduction_rate' => (float) $settingsVersion->absent_deduction_rate,
                        'rounding_mode' => (string) $settingsVersion->rounding_mode,
                        'rounding_unit' => (int) $settingsVersion->rounding_unit,
                    ],
                ]
            );

            DB::afterCommit(function () use ($payroll, $actorId) {
                $actorName = $actorId ? User::find($actorId)?->name : null;
                $this->emailService->sendPayrollDraftCreatedNotification($payroll, $actorName);
            });

            return $payroll->load([
                'payrollSettingVersion.updatedBy',
                'payrollDetails.staffMember.user',
                'payrollDetails.staffMember.jobInformation.team',
                'payrollDetails.staffMember.bankInformation',
            ]);
        });
    }

    /**
     * Build a single payroll detail row for an employee.
     * Extracted to reduce memory footprint during batch processing.
     */
    private function buildPayrollDetailRow(
        StaffMemberProfile $employee,
        Payroll $payroll,
        PayrollSettingVersion $settingsVersion,
        Carbon $startOfMonth,
        Carbon $endOfMonth,
        int $workingDays,
        float $deductionRate
    ): array {
        $jobInfo = $employee->jobInformation;
        $originalSalary = $jobInfo->monthly_salary ?? 0;

        $fairnessSummary = $this->attendanceClassifier->summarizePeriod(
            $employee->id,
            $startOfMonth,
            $endOfMonth
        );

        $effectiveWorkingDays = (int) ($fairnessSummary['effective_working_days'] ?? 0);
        $dailySalary = (float) ($fairnessSummary['daily_rate'] ?? 0);
        $deductionDays = (float) ($fairnessSummary['deduction_days'] ?? 0);
        $legacyDailySalary = $workingDays > 0 ? ((float) $originalSalary / $workingDays) : 0;
        $deduction = $deductionDays * $legacyDailySalary * $deductionRate;

        $attendedDays = (int) ($fairnessSummary['attended_days'] ?? 0);
        $lateDays = (int) ($fairnessSummary['late_days'] ?? 0);
        $sickDays = (int) ($fairnessSummary['sick_days'] ?? 0);
        $absentDays = (int) ($fairnessSummary['absent_days'] ?? 0);
        $warningFlags = $fairnessSummary['warning_flags'] ?? [];

        // ── Overtime Calculation ──────────────────────────────────────
        // Computed before tax: paid overtime is taxable employment income for the
        // same month, so it belongs in the TER gross (PMK 168/2023 Art. 5, 8).
        $approvedOvertimeRecords = OvertimeRecord::query()
            ->approved()
            ->forStaffMember($employee->id)
            ->forPeriod($startOfMonth, $endOfMonth)
            ->get();

        $overtimeResult = $this->overtimeCalculationService->calculateOvertimePay(
            (float) $originalSalary,
            $approvedOvertimeRecords
        );

        $overtimeAmount = $overtimeResult['total_amount'];
        $overtimeHours = $overtimeResult['total_hours'];
        $overtimeRecordsCount = $approvedOvertimeRecords->count();

        // Add overtime to final salary
        $finalSalary = max(0, $originalSalary - $deduction) + $overtimeAmount;

        return [
            'payroll_id' => $payroll->id,
            'staff_member_id' => $employee->id,
            'original_salary' => $originalSalary,
            'final_salary' => $finalSalary,
            'effective_working_days' => $effectiveWorkingDays,
            'daily_rate' => round($dailySalary, 2),
            'attended_days' => $attendedDays,
            'present_days' => (int) ($fairnessSummary['present_days'] ?? 0),
            'late_days' => $lateDays,
            'half_day_count' => (int) ($fairnessSummary['half_day_count'] ?? 0),
            'paid_leave_days' => (int) ($fairnessSummary['paid_leave_days'] ?? 0),
            'unpaid_leave_days' => (int) ($fairnessSummary['unpaid_leave_days'] ?? 0),
            'holiday_days' => (int) ($fairnessSummary['holiday_days'] ?? 0),
            'sick_days' => $sickDays,
            'absent_days' => $absentDays,
            'deduction_days' => round($deductionDays, 2),
            'deduction_amount' => round($deduction, 2),
            'overtime_hours' => round($overtimeHours, 2),
            'overtime_amount' => round($overtimeAmount, 2),
            'overtime_records_count' => $overtimeRecordsCount,
            'pph21_amount' => 0,
            'tax_calculation_meta' => null,
            'policy_mismatch_days' => (int) ($fairnessSummary['policy_mismatch_days'] ?? 0),
            'warning_flags' => empty($warningFlags) ? null : json_encode(array_values($warningFlags), JSON_THROW_ON_ERROR),
            'notes' => $this->buildPayrollNote($settingsVersion, [
                'working_days' => $workingDays,
                'attended_days' => $attendedDays,
                'late_days' => $lateDays,
                'sick_days' => $sickDays,
                'permission_days' => 0,
                'absent_days' => $absentDays,
                'deduction' => $deduction,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function getGenerateReadiness(string $salaryMonth): array
    {
        return $this->readinessService->getGenerateReadiness($salaryMonth, $this->resolveCompanyId());
    }

    public function getReadinessDashboard(string $salaryMonth): array
    {
        return $this->readinessService->getReadinessDashboard($salaryMonth, $this->resolveCompanyId());
    }

    public function getReadinessTeamSummary(string $salaryMonth): array
    {
        return $this->readinessService->getReadinessTeamSummary($salaryMonth, $this->resolveCompanyId());
    }

    public function getReconciliation(string $payrollId, array $filters = []): array
    {
        return $this->reconciliationService->getReconciliation($payrollId, $filters);
    }

    public function resolveReconciliationException(string $payrollId, array $data, ?int $actorId = null): array
    {
        return $this->reconciliationService->resolveReconciliationException($payrollId, $data, $actorId);
    }

    public function getReconciliationResolutions(string $payrollId): array
    {
        return $this->reconciliationService->getReconciliationResolutions($payrollId);
    }

    public function updatePayrollDetail(string $id, array $data, ?int $actorId = null): PayrollDetail
    {
        return $this->taxIntegration->transaction(function () use ($id, $data, $actorId) {
            $payrollDetail = PayrollDetail::findOrFail($id);
            $payroll = Payroll::whereKey($payrollDetail->payroll_id)->lockForUpdate()->firstOrFail();
            $payrollDetail->setRelation('payroll', $payroll);

            if (isset($data['updated_at']) && $data['updated_at'] !== $payrollDetail->updated_at->toISOString()) {
                throw new ConcurrentModificationException;
            }

            if (in_array($payrollDetail->payroll->status, [PayrollStatus::APPROVED, PayrollStatus::PAID], true)) {
                throw new PayrollStateException('Cannot update payroll details for a payroll that has already been approved or paid.');
            }

            $updateData = [];
            if (isset($data['notes'])) {
                $updateData['notes'] = $data['notes'];
            }
            if (array_key_exists('final_salary', $data) || array_key_exists('taxable_adjustment_amount', $data)) {
                throw new PayrollStateException('Payroll amounts are derived. Submit sourced corrections through PayrollAdjustment.');
            }

            $payrollDetail->update($updateData);

            if (! empty($updateData)) {
                $this->activityLogger->log(
                    $payrollDetail->payroll_id,
                    'detail_updated',
                    'Payroll detail updated',
                    'Payroll detail values were reviewed and updated.',
                    $actorId,
                    [
                        'payroll_detail_id' => $payrollDetail->id,
                        'staff_member_id' => $payrollDetail->staff_member_id,
                        'changed_fields' => array_keys($updateData),
                    ]
                );
            }

            return $payrollDetail->load([
                'staffMember.user',
                'staffMember.jobInformation.team',
                'payroll',
            ]);
        });
    }

    public function approvePayroll(string $payrollId, ?int $actorId = null): Payroll
    {
        // Use NOWAIT to fail immediately if another process holds the lock,
        try {
            return $this->taxIntegration->transaction(function () use ($payrollId, $actorId) {
                $payroll = Payroll::query()
                    ->whereKey($payrollId)
                    ->lock('for update nowait')
                    ->firstOrFail();

                if ($payroll->status === PayrollStatus::PAID) {
                    throw new PayrollAlreadyPaidException('Payroll has already been paid and cannot be approved.');
                }

                if ($payroll->status === PayrollStatus::APPROVED) {
                    throw new PayrollStateException('Payroll has already been approved.');
                }

                if ($payroll->status !== PayrollStatus::PENDING) {
                    throw new PayrollStateException(sprintf(
                        'Payroll must be in "pending" status to be approved. Current status: "%s".',
                        $payroll->status->value
                    ));
                }

                $this->taxIntegration->refreshPayroll($payroll);
                $steps = $this->approvalService->synchronize($payroll);
                if ($steps->isNotEmpty()) {
                    $this->approvalService->approveForActor($payroll, $actorId);
                    if ($this->approvalService->currentApprovals($payroll)->contains(fn ($step) => $step->status !== PayrollApproval::STATUS_APPROVED)) {
                        return $payroll->loadCount('payrollDetails');
                    }
                }
                $this->approvalService->assertComplete($payroll);

                $payroll->update([
                    'status' => PayrollStatus::APPROVED,
                ]);

                $this->activityLogger->log(
                    $payroll->id,
                    'approved',
                    'Payroll approved for payment',
                    'Payroll review was completed and the payroll is ready to be marked as paid.',
                    $actorId
                );

                DB::afterCommit(function () use ($payroll, $actorId) {
                    $actorName = $actorId ? User::find($actorId)?->name : null;
                    $this->emailService->sendPayrollApprovedNotification($payroll, $actorName);
                });

                return $payroll->loadCount('payrollDetails');
            });
        } catch (QueryException $e) {
            if ($this->isLockContentionError($e)) {
                throw new \Exception('This payroll is currently being processed by another user. Please try again in a few moments.');
            }
            throw $e;
        }
    }

    public function markAsPaid(string $payrollId, string $paymentDate, ?int $actorId = null): Payroll
    {
        // Use NOWAIT to fail immediately if another process holds the lock,
        try {
            $result = $this->taxIntegration->transaction(function () use ($payrollId, $paymentDate, $actorId) {
                $payroll = Payroll::query()
                    ->whereKey($payrollId)
                    ->lock('for update nowait')
                    ->firstOrFail();

                if ($payroll->status === PayrollStatus::PAID) {
                    throw new PayrollAlreadyPaidException('Payroll has already been paid and cannot be modified.');
                }

                if ($payroll->status !== PayrollStatus::APPROVED) {
                    throw new PayrollStateException(sprintf(
                        'Payroll must be in "approved" status to be marked as paid. Current status: "%s".',
                        $payroll->status->value
                    ));
                }

                $this->approvalService->assertComplete($payroll);

                $reconciliation = $this->reconciliationService->getReconciliation((string) $payroll->id);
                $criticalCount = (int) ($reconciliation['summary']['unresolved_critical_count'] ?? 0);

                if ($criticalCount > 0) {
                    $this->activityLogger->log(
                        $payroll->id,
                        'payment_blocked_reconciliation',
                        'Payroll payment blocked by reconciliation',
                        'Mark as paid was blocked because critical reconciliation issues remain unresolved.',
                        $actorId,
                        [
                            'critical_count' => $criticalCount,
                            'critical_staff_member_ids' => $reconciliation['summary']['critical_staff_member_ids'] ?? [],
                        ]
                    );

                    return [
                        'blocked' => true,
                        'message' => sprintf(
                            'Payroll cannot be marked as paid because %d critical reconciliation issue(s) remain. Complete employee bank information and regenerate payroll before retrying.',
                            $criticalCount
                        ),
                        'details' => [
                            'critical_count' => $criticalCount,
                            'critical_staff_member_ids' => $reconciliation['summary']['critical_staff_member_ids'] ?? [],
                        ],
                    ];
                }

                $settled = $this->taxIntegration->settlePayroll($payroll, $paymentDate);
                $payroll->refresh();
                if (! $settled || $payroll->status !== PayrollStatus::APPROVED) {
                    return [
                        'blocked' => true,
                        'message' => 'Settlement changed the approved calculation. Approve the recalculated payroll before retrying payment.',
                        'details' => ['reason' => 'settlement_changed'],
                    ];
                }
                $this->approvalService->assertComplete($payroll);
                $payroll->update([
                    'status' => PayrollStatus::PAID,
                    'payment_date' => Carbon::parse($paymentDate)->format('Y-m-d'),
                ]);

                $this->activityLogger->log(
                    $payroll->id,
                    'marked_paid',
                    'Payroll marked as paid',
                    'Payroll was finalized and employee notifications were queued automatically.',
                    $actorId,
                    [
                        'payment_date' => Carbon::parse($paymentDate)->format('Y-m-d'),
                    ]
                );

                $correctionCount = (int) $payroll->correction_count;

                DB::afterCommit(function () use ($payroll, $correctionCount) {
                    if ($correctionCount > 0) {
                        $this->sendCorrectionNotifications($payroll, $correctionCount);
                    } else {
                        $this->emailService->sendPayrollPaidNotifications(
                            $payroll->id,
                            PayrollNotificationDelivery::TRIGGER_AUTO_PAID
                        );
                    }
                });

                return [
                    'blocked' => false,
                    'payroll' => $payroll->loadCount('payrollDetails'),
                ];
            });

            // Throw after transaction commits so activity log is persisted
            if (($result['blocked'] ?? false) === true) {
                throw new PayrollReconciliationBlockedException(
                    (string) ($result['message'] ?? 'Payroll payment was blocked by reconciliation issues.'),
                    (array) ($result['details'] ?? [])
                );
            }

            return $result['payroll'];
        } catch (QueryException $e) {
            if ($this->isLockContentionError($e)) {
                throw new \Exception('This payroll is currently being processed by another user. Please try again in a few moments.');
            }
            throw $e;
        }
    }

    public function reopenPayroll(string $payrollId, string $reason, ?int $actorId = null): Payroll
    {
        // Use NOWAIT to fail immediately if another process holds the lock,
        try {
            return $this->taxIntegration->transaction(function () use ($payrollId, $reason, $actorId) {
                $payroll = Payroll::query()
                    ->whereKey($payrollId)
                    ->lock('for update nowait')
                    ->firstOrFail();

                if ($payroll->status === PayrollStatus::PENDING) {
                    throw new \Exception('Payroll is already in pending status');
                }

                if ($payroll->status === PayrollStatus::PROCESSING) {
                    throw new \Exception('Processing payroll cannot be reopened for correction');
                }

                if ($payroll->status === PayrollStatus::PAID) {
                    throw new \Exception('Payroll must be unapproved before it can be reopened. Please unapprove the payroll first to move it from paid to approved status.');
                }

                if ($payroll->status !== PayrollStatus::APPROVED) {
                    throw new \Exception('Only approved payroll can be reopened for correction');
                }

                // Check correction count limit
                if ($payroll->correction_count >= self::MAX_CORRECTION_COUNT) {
                    throw new PayrollStateException(sprintf(
                        'Payroll has reached maximum correction limit (%d). Cannot reopen further.',
                        self::MAX_CORRECTION_COUNT
                    ));
                }

                $previousStatus = $payroll->status;
                $previousPaymentDate = optional($payroll->payment_date)?->format('Y-m-d');
                $newCorrectionCount = ((int) $payroll->correction_count) + 1;
                $this->approvalService->invalidate($payroll, $actorId);

                $payroll->update([
                    'status' => PayrollStatus::PENDING,
                    'payment_date' => null,
                    'correction_count' => $newCorrectionCount,
                ]);

                $this->activityLogger->log(
                    $payroll->id,
                    'reopened_for_correction',
                    'Payroll reopened for correction',
                    'Payroll was reopened to pending status so corrections can be applied before approval/payment.',
                    $actorId,
                    [
                        'reason' => trim($reason),
                        'previous_status' => $previousStatus,
                        'previous_payment_date' => $previousPaymentDate,
                        'correction_count' => $newCorrectionCount,
                    ]
                );

                return $payroll->loadCount('payrollDetails');
            });
        } catch (QueryException $e) {
            if ($this->isLockContentionError($e)) {
                throw new \Exception('This payroll is currently being processed by another user. Please try again in a few moments.');
            }
            throw $e;
        }
    }

    public function resendNotifications(string $payrollId, ?int $actorId = null): Payroll
    {
        return $this->notificationService->resendNotifications($payrollId, $actorId);
    }

    public function getNotificationDeliverySummary(string $payrollId): array
    {
        return $this->notificationService->getNotificationDeliverySummary($payrollId);
    }

    public function getBpjsRateHistory()
    {
        return BpjsRate::query()
            ->orderBy('component')
            ->orderBy('risk_class')
            ->orderByDesc('effective_date')
            ->get()
            ->map(function (BpjsRate $rate) {
                return [
                    'id' => $rate->id,
                    'component' => $rate->component,
                    'risk_class' => $rate->risk_class ? (int) $rate->risk_class : null,
                    'description' => $rate->description,
                    'employee_rate' => (float) $rate->employee_rate,
                    'employer_rate' => (float) $rate->employer_rate,
                    'max_salary_base' => $rate->max_salary_base !== null
                        ? (float) $rate->max_salary_base
                        : null,
                    'effective_date' => optional($rate->effective_date)->toDateString(),
                    'valid_until' => optional($rate->valid_until)->toDateString(),
                    'effective_at' => optional($rate->updated_at)->toIso8601String(),
                    'created_at' => optional($rate->created_at)->toIso8601String(),
                    'updated_at' => optional($rate->updated_at)->toIso8601String(),
                ];
            })
            ->values();
    }

    public function getStatistics()
    {
        return $this->analyticsService->getStatistics();
    }

    public function getComparison(string $month1, string $month2): array
    {
        return $this->analyticsService->getComparison($month1, $month2);
    }

    public function getAnalytics(int $months = 6): array
    {
        return $this->analyticsService->getAnalytics($months);
    }

    public function getPayrollStatistics(string $payrollId)
    {
        return $this->analyticsService->getPayrollStatistics($payrollId);
    }

    public function getPayrollReportRows(array $filters): SupportCollection
    {
        return $this->reportService->getPayrollReportRows($filters);
    }

    public function getActivityLogs(string $payrollId): SupportCollection
    {
        Payroll::findOrFail($payrollId);

        return PayrollActivityLog::with('actor')
            ->where('payroll_id', $payrollId)
            ->orderByDesc('occurred_at')
            ->get();
    }

    public function getSettingVersionDiff(int $versionId): array
    {
        return $this->analyticsService->getSettingVersionDiff($versionId);
    }

    public function getApprovalPolicies(): Collection
    {
        return PayrollApprovalPolicy::query()
            ->orderBy('approval_order')
            ->get();
    }

    public function createApprovalPolicy(array $data): PayrollApprovalPolicy
    {
        return PayrollApprovalPolicy::create($data);
    }

    public function updateApprovalPolicy(int $id, array $data): PayrollApprovalPolicy
    {
        $policy = PayrollApprovalPolicy::findOrFail($id);
        $policy->update($data);

        return $policy;
    }

    public function deleteApprovalPolicy(int $id): void
    {
        $this->taxIntegration->transaction(function () use ($id) {
            $policy = PayrollApprovalPolicy::findOrFail($id);
            if ($policy->approvals()->exists()) {
                throw new PayrollStateException('Approval policies with approval history cannot be deleted. Deactivate the policy instead.');
            }

            $policy->delete();
        });
    }

    public function getApprovalStatus(string $payrollId): array
    {
        $payroll = Payroll::findOrFail($payrollId);

        $approvals = $this->approvalService->currentApprovals($payroll);

        $allApproved = $approvals->isNotEmpty() && $approvals->every(fn (PayrollApproval $a) => $a->status === PayrollApproval::STATUS_APPROVED);
        $hasRejection = $approvals->contains(fn (PayrollApproval $a) => $a->status === PayrollApproval::STATUS_REJECTED);

        return [
            'payroll_id' => (int) $payroll->id,
            'is_multi_step' => $approvals->isNotEmpty(),
            'all_approved' => $allApproved,
            'has_rejection' => $hasRejection,
            'approvals' => $approvals->map(function (PayrollApproval $approval) {
                return [
                    'id' => $approval->id,
                    'revision' => $approval->revision,
                    'policy_name' => $approval->policy?->name,
                    'required_role' => $approval->policy_snapshot['required_role'] ?? $approval->policy?->required_role,
                    'approval_order' => $approval->policy_snapshot['approval_order'] ?? $approval->policy?->approval_order,
                    'status' => $approval->status,
                    'approver' => $approval->approver ? [
                        'id' => $approval->approver->id,
                        'name' => $approval->approver->name,
                    ] : null,
                    'notes' => $approval->notes,
                    'approved_at' => $approval->approved_at?->toIso8601String(),
                ];
            })->all(),
        ];
    }

    public function submitApprovalDecision(string $payrollId, array $data, ?int $actorId = null): array
    {
        // Use NOWAIT to fail immediately if another process holds the lock,
        try {
            return $this->taxIntegration->transaction(function () use ($payrollId, $data, $actorId) {
                $payroll = Payroll::query()
                    ->whereKey($payrollId)
                    ->lock('for update nowait')
                    ->firstOrFail();

                if (! in_array($payroll->status, [PayrollStatus::PENDING, PayrollStatus::APPROVED], true)) {
                    throw new \Exception('Payroll must be pending or approved to submit approval decisions');
                }

                if ($payroll->status !== PayrollStatus::PENDING) {
                    throw new PayrollStateException('Payroll must be pending to submit a new decision.');
                }
                $this->taxIntegration->refreshPayroll($payroll);
                $approvals = $this->approvalService->synchronize($payroll);

                if ($approvals->isEmpty()) {
                    throw new \Exception('No approval steps found for this payroll');
                }

                if ($approvals->contains('status', PayrollApproval::STATUS_REJECTED)) {
                    throw new PayrollStateException('Payroll has a rejected approval step. Reopen it before requesting fresh approvals.');
                }
                $actor = $actorId ? User::find($actorId) : null;
                $targetApproval = $approvals->first(fn (PayrollApproval $approval) => $approval->status === PayrollApproval::STATUS_PENDING
                    && $actor?->hasRole($approval->policy_snapshot['required_role']));
                if (! $targetApproval) {
                    throw new PayrollStateException('No pending approval step found for your role');
                }

                $status = $data['status']; // 'approved' or 'rejected'
                $targetApproval->update([
                    'status' => $status,
                    'approver_id' => $actorId,
                    'notes' => $data['notes'] ?? null,
                    'approved_at' => $status === PayrollApproval::STATUS_APPROVED ? now() : null,
                ]);

                $this->activityLogger->log(
                    $payroll->id,
                    'approval_decision',
                    'Approval decision submitted',
                    sprintf(
                        'Approval step "%s" was %s.',
                        $targetApproval->policy?->name ?? 'Unknown',
                        $status
                    ),
                    $actorId,
                    [
                        'approval_id' => $targetApproval->id,
                        'policy_name' => $targetApproval->policy?->name,
                        'decision' => $status,
                    ]
                );

                // Check if all approvals are now approved
                $allApproved = $this->approvalService->currentApprovals($payroll)
                    ->every(fn (PayrollApproval $approval) => $approval->status === PayrollApproval::STATUS_APPROVED);

                if ($allApproved && $payroll->status === PayrollStatus::PENDING) {
                    $payroll->update(['status' => PayrollStatus::APPROVED]);

                    $this->activityLogger->log(
                        $payroll->id,
                        'approved',
                        'Payroll approved via multi-step approval',
                        'All required approval steps have been completed.',
                        $actorId
                    );

                    DB::afterCommit(function () use ($payroll, $actorId) {
                        $actorName = $actorId ? User::find($actorId)?->name : null;
                        $this->emailService->sendPayrollApprovedNotification($payroll, $actorName);
                    });
                }

                return $this->getApprovalStatus($payrollId);
            });
        } catch (QueryException $e) {
            if ($this->isLockContentionError($e)) {
                throw new \Exception('This payroll is currently being processed by another user. Please try again in a few moments.');
            }
            throw $e;
        }
    }

    public function getMyPayslipsPaginated(
        int $staffMemberId,
        ?string $search,
        ?int $year,
        int $rowPerPage
    ) {
        return PayrollDetail::query()
            ->select('payroll_details.*')
            ->with([
                'payroll',
                'staffMember.user',
                'staffMember.jobInformation.team',
            ])
            ->join('payrolls', 'payrolls.id', '=', 'payroll_details.payroll_id')
            ->where('staff_member_id', $staffMemberId)
            ->where('payrolls.status', PayrollStatus::PAID)
            ->when($year, function ($query, $yearValue) {
                $query->whereYear('payrolls.salary_month', $yearValue);
            })
            ->when($search, function ($query, $searchValue) {
                $query->where('payrolls.salary_month', 'like', '%'.$searchValue.'%');
            })
            ->orderByDesc('payrolls.salary_month')
            ->paginate($rowPerPage);
    }

    public function findOwnedPaidPayslipOrFail(string $id, int $staffMemberId)
    {
        $payslip = PayrollDetail::with([
            'payroll.payrollSettingVersion',
            'staffMember.user',
            'staffMember.jobInformation.team',
            'staffMember.bankInformation',
        ])
            ->where('id', $id)
            ->where('staff_member_id', $staffMemberId)
            ->whereHas('payroll', function ($query) {
                $query->where('status', PayrollStatus::PAID);
            })
            ->firstOrFail();

        $targetPeriodId = $payslip->payroll?->attendance_period_id;
        $appliedAdjustments = collect();

        if ($targetPeriodId) {
            $appliedAdjustments = PayrollAdjustment::query()
                ->where('staff_member_id', $payslip->staff_member_id)
                ->where('target_period_id', $targetPeriodId)
                ->where('status', PayrollAdjustment::STATUS_APPLIED)
                ->orderBy('id')
                ->get();
        }

        $payslip->setRelation('appliedAdjustments', $appliedAdjustments);

        return $payslip;
    }

    private function sendCorrectionNotifications(Payroll $payroll, int $correctionCount): void
    {
        $details = PayrollDetail::with(['staffMember.user'])
            ->where('payroll_id', $payroll->id)
            ->get();

        foreach ($details as $detail) {
            $user = $detail->staffMember?->user;
            if ($user) {
                $user->notify(new PayrollCorrected($detail, $correctionCount));
            }
        }
    }

    private function calculateWorkingDays(Carbon $startDate, Carbon $endDate): int
    {
        $workingDays = 0;
        $currentDate = $startDate->copy();

        while ($currentDate->lte($endDate)) {
            if (! $currentDate->isWeekend()) {
                $workingDays++;
            }
            $currentDate->addDay();
        }

        return $workingDays;
    }

    private function resolveWorkingDays(PayrollSetting|PayrollSettingVersion $settings, Carbon $startDate, Carbon $endDate): int
    {
        if ($settings->working_days_mode === 'fixed' && (int) $settings->default_working_days > 0) {
            return (int) $settings->default_working_days;
        }

        return $this->calculateWorkingDays($startDate, $endDate);
    }

    private function buildPayrollNote(PayrollSetting|PayrollSettingVersion $settings, array $context): string
    {
        $template = $settings->note_template ?: PayrollSetting::DEFAULT_NOTE_TEMPLATE;

        return strtr($template, [
            '{working_days}' => (string) $context['working_days'],
            '{attended_days}' => (string) $context['attended_days'],
            '{late_days}' => (string) $context['late_days'],
            '{sick_days}' => (string) $context['sick_days'],
            '{permission_days}' => (string) $context['permission_days'],
            '{absent_days}' => (string) $context['absent_days'],
            '{deduction}' => number_format((float) $context['deduction'], 0, ',', '.'),
        ]);
    }

    /**
     * Determine if a QueryException is caused by a lock contention (NOWAIT conflict).
     * Checks SQLSTATE code for lock-related errors across MySQL drivers.
     */
    private function isLockContentionError(QueryException $e): bool
    {
        $code = $e->getCode();
        // SQLSTATE 40001 = serialization failure (deadlock / lock timeout)
        if ($code === '40001') {
            return true;
        }
        // MySQL NOWAIT-specific: error 3572 (Statement aborted because lock(s) could not be acquired immediately)
        $previous = $e->getPrevious();
        if ($previous && str_contains($previous->getMessage(), 'lock(s) could not be acquired immediately')) {
            return true;
        }
        // SQLite: NOWAIT not supported but catch the pattern for test environments
        if ($code === 'HY000' && str_contains($e->getMessage(), 'database is locked')) {
            return true;
        }

        return false;
    }

    private function applyApprovedAdjustmentsToPayroll(Payroll $payroll, AttendancePeriod $targetPeriod): int
    {
        $payrollDetails = PayrollDetail::query()
            ->select(['id', 'staff_member_id', 'original_salary', 'final_salary'])
            ->where('payroll_id', $payroll->id)
            ->get();

        if ($payrollDetails->isEmpty()) {
            return 0;
        }

        $employeeIds = $payrollDetails
            ->pluck('staff_member_id')
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $approvedAdjustments = PayrollAdjustment::query()
            ->approvedForTargetPeriod((int) $targetPeriod->id)
            ->whereIn('staff_member_id', $employeeIds)
            ->orderBy('id')
            ->get();

        if ($approvedAdjustments->isEmpty()) {
            return 0;
        }

        $approvedAdjustmentsByEmployee = $approvedAdjustments->groupBy('staff_member_id');
        $appliedAdjustmentIds = [];

        foreach ($payrollDetails as $payrollDetail) {
            /** @var PayrollDetail $payrollDetail */
            $employeeAdjustments = $approvedAdjustmentsByEmployee->get((int) $payrollDetail->staff_member_id, collect());

            if ($employeeAdjustments->isEmpty()) {
                continue;
            }

            $totalAmountDelta = round((float) $employeeAdjustments->sum(function (PayrollAdjustment $adjustment) {
                return (float) $adjustment->amount_delta;
            }), 0);

            if ($totalAmountDelta !== 0.0) {
                $adjustedFinalSalary = max(
                    0,
                    round((float) $payrollDetail->final_salary + $totalAmountDelta, 2)
                );

                $payrollDetail->update([
                    'final_salary' => $adjustedFinalSalary,
                    'taxable_adjustment_amount' => $totalAmountDelta,
                ]);
            }

            $appliedAdjustmentIds = array_merge(
                $appliedAdjustmentIds,
                $employeeAdjustments->pluck('id')->all()
            );
        }

        if (! empty($appliedAdjustmentIds)) {
            PayrollAdjustment::query()
                ->whereIn('id', array_values(array_unique($appliedAdjustmentIds)))
                ->update([
                    'status' => PayrollAdjustment::STATUS_APPLIED,
                    'updated_at' => now(),
                ]);
        }

        return count(array_unique($appliedAdjustmentIds));
    }
}
