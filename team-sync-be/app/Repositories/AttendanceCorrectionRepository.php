<?php

namespace App\Repositories;

use App\Interfaces\AttendanceCorrectionRepositoryInterface;
use App\Interfaces\AttendanceRepositoryInterface;
use App\Interfaces\DashboardRepositoryInterface;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\User;
use App\Repositories\Concerns\ScopesManagerAttendance;
use App\Services\Attendance\AttendanceClassifier;
use App\Services\EmailService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AttendanceCorrectionRepository implements AttendanceCorrectionRepositoryInterface
{
    use ScopesManagerAttendance;

    private AttendanceClassifier $attendanceClassifier;

    private EmailService $emailService;

    public function __construct(AttendanceClassifier $attendanceClassifier, EmailService $emailService)
    {
        $this->attendanceClassifier = $attendanceClassifier;
        $this->emailService = $emailService;
    }

    public function getAllPaginated(?string $search, int $rowPerPage, ?string $status = null)
    {
        return $this->scopeAttendanceQueryForManager(
            AttendanceCorrection::with(['staffMember.user', 'attendance', 'reviewer'])
        )
            ->when($search, function ($query, $search) {
                $query->whereHas('staffMember.user', function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%");
                });
            })
            ->when($status, function ($query, $status) {
                $query->where('status', $status);
            })
            ->orderBy('created_at', 'desc')
            ->paginate($rowPerPage);
    }

    public function getMyCorrections()
    {
        $profileId = Auth::user()->staffMemberProfile?->id;

        if (! $profileId) {
            return collect();
        }

        $employeeId = $profileId;

        return AttendanceCorrection::query()
            ->with(['attendance'])
            ->where('staff_member_id', $employeeId)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function getById(string $id)
    {
        $correction = AttendanceCorrection::with(['staffMember.user', 'attendance', 'reviewer'])->find($id);

        if (! $correction) {
            throw new ModelNotFoundException('Attendance Correction not found.');
        }

        if (Auth::user()?->hasRole('manager') && ! Auth::user()->hasAnyRole(['hr', 'superadmin'])
            && ! in_array($correction->staff_member_id, $this->getManageableEmployeeIdsForManager(), true)) {
            throw new AuthorizationException('You can only access attendance corrections from your direct reports.');
        }

        // Check if employee tries to read someone else's request
        /** @var User $user */
        $user = Auth::user();
        $profileId = $user->staffMemberProfile?->id;

        if ($user->hasRole('staff') && $profileId && $correction->staff_member_id !== $profileId) {
            throw new AuthorizationException('You are not authorized to view this request.');
        }

        return $correction;
    }

    public function store(array $data)
    {
        $attendance = Attendance::with('attendancePeriod')->find($data['attendance_id']);

        if (! $attendance) {
            throw new ModelNotFoundException('Attendance record not found.');
        }

        if ($attendance->attendancePeriod && $attendance->attendancePeriod->status === 'locked') {
            throw new \Exception('Pengajuan koreksi tidak dapat diproses karena periode absensi untuk tanggal tersebut sudah ditutup atau dikunci oleh HR.');
        }

        $profileId = Auth::user()->staffMemberProfile?->id;

        if (! $profileId) {
            throw new \Exception('Your user account is not linked to a staff profile. Correction failed.');
        }

        $employeeId = $profileId;

        if ($attendance->staff_member_id !== $employeeId) {
            throw new AuthorizationException('You are not authorized to request correction for this attendance.');
        }

        return DB::transaction(function () use ($data, $attendance, $employeeId) {
            $existingPending = AttendanceCorrection::where('attendance_id', $attendance->id)
                ->where('status', 'pending')
                ->first();

            if ($existingPending) {
                throw new \Exception('You already have a pending correction request for this attendance.');
            }

            $correction = AttendanceCorrection::create([
                'attendance_id' => $attendance->id,
                'staff_member_id' => $employeeId,
                'original_check_in' => $attendance->check_in,
                'original_check_out' => $attendance->check_out,
                'requested_check_in' => $data['requested_check_in'] ?? null,
                'requested_check_out' => $data['requested_check_out'] ?? null,
                'reason' => $data['reason'],
                'status' => 'pending',
            ]);

            DB::afterCommit(function () use ($correction) {
                $this->emailService->sendAttendanceCorrectionCreatedNotification($correction);
            });

            return $correction;
        });
    }

    public function approve(string $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $correction = $this->getById($id);

            if ($correction->status !== 'pending') {
                throw new \Exception('This request has already been processed.');
            }

            $this->ensureNotSelfApproval($correction);

            $attendance = $correction->attendance;

            if ($attendance->attendancePeriod && $attendance->attendancePeriod->status === 'locked') {
                throw new \Exception('Koreksi tidak dapat disetujui karena periode absensi untuk tanggal tersebut sudah ditutup atau dikunci oleh HR.');
            }

            $correction->update([
                'status' => 'approved',
                'reviewed_by' => Auth::id(),
                'review_notes' => $data['review_notes'] ?? null,
            ]);

            // Apply changes to attendance record
            $attendanceData = [];
            if ($correction->requested_check_in) {
                $attendanceData['check_in'] = $correction->requested_check_in;
            }
            if ($correction->requested_check_out) {
                $attendanceData['check_out'] = $correction->requested_check_out;
            }

            if (! empty($attendanceData)) {
                $attendance->update($attendanceData);
                $attendance->refresh();
            }

            // Recalculate worked_minutes from the refreshed model
            $workedMinutes = 0;
            if ($attendance->check_in && $attendance->check_out) {
                $workedMinutes = max(0, Carbon::parse($attendance->check_in)
                    ->diffInMinutes(Carbon::parse($attendance->check_out)));
            }

            // Re-classify attendance to get the correct status
            $classification = $this->attendanceClassifier->classify($attendance->staff_member_id, $attendance->date);

            $attendance->update([
                'status' => $classification['status'],
                'worked_minutes' => $workedMinutes,
            ]);

            DB::afterCommit(function () use ($correction) {
                $this->emailService->sendAttendanceCorrectionApprovedNotification($correction);
            });

            $this->clearStatisticsCache((int) $correction->staff_member_id);

            return $correction;
        });
    }

    public function reject(string $id, array $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $correction = $this->getById($id);

            if ($correction->status !== 'pending') {
                throw new \Exception('This request has already been processed.');
            }

            $this->ensureNotSelfApproval($correction);

            $correction->update([
                'status' => 'rejected',
                'reviewed_by' => Auth::id(),
                'review_notes' => $data['review_notes'] ?? null,
            ]);

            DB::afterCommit(function () use ($correction) {
                $this->emailService->sendAttendanceCorrectionRejectedNotification($correction);
            });

            $this->clearStatisticsCache((int) $correction->staff_member_id);

            return $correction;
        });
    }

    /**
     * Enforce separation of duties: a reviewer cannot approve/reject their own
     * correction request, regardless of role (staff, manager, HR, superadmin).
     */
    private function ensureNotSelfApproval(AttendanceCorrection $correction): void
    {
        $actorProfileId = Auth::user()?->staffMemberProfile?->id;

        if ($actorProfileId && (int) $correction->staff_member_id === (int) $actorProfileId) {
            throw new AuthorizationException('You cannot approve or reject your own correction request.');
        }
    }

    private function clearStatisticsCache(?int $employeeId = null): void
    {
        app(AttendanceRepositoryInterface::class)->clearAttendanceCache();
        app(DashboardRepositoryInterface::class)->clearDashboardCache($employeeId);
    }
}
