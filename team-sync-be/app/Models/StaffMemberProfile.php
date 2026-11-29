<?php

namespace App\Models;

use App\Support\SensitiveData;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Searchable;

/**
 * @property int $id
 * @property int $user_id
 * @property string $code
 */
class StaffMemberProfile extends Model
{
    use HasFactory, Searchable, SoftDeletes;

    protected $appends = ['full_name', 'email'];

    protected $fillable = [
        'user_id',
        'company_id',
        'code',
        'identity_number',
        'identity_number_hash',
        'npwp',
        'nik_taxpayer_accepted_hash',
        'nik_taxpayer_accepted_at',
        'nik_taxpayer_accepted_by',
        'bpjs_ketenagakerjaan',
        'bpjs_kesehatan',
        'ptkp_status',
        'phone',
        'date_of_birth',
        'gender',
        'religion',
        'marital_status',
        'blood_type',
        'place_of_birth',
        'address',
        'city',
        'postal_code',
        'last_education',
        'seniority_level',
    ];

    protected function casts(): array
    {
        return [
            'identity_number' => 'encrypted',
            'npwp' => 'encrypted',
            'bpjs_ketenagakerjaan' => 'encrypted',
            'bpjs_kesehatan' => 'encrypted',
            'date_of_birth' => 'date',
            'nik_taxpayer_accepted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Profiles created outside the API (factory, seeders) must still belong
        // to the current company, otherwise company timezone reads fall back.
        static::creating(function (self $profile) {
            if (! array_key_exists('company_id', $profile->getAttributes())) {
                $profile->company_id = $profile->user?->company_id ?? Company::current()?->id;
            }
        });

        static::saving(function (self $profile) {
            $profile->identity_number_hash = SensitiveData::hash($profile->identity_number);
        });
    }

    /**
     * Whether the employee has a recognised taxpayer identity (NPWP or accepted NIK).
     *
     * Per PENG-6/PJ.09/2024: an integrated NIK accepted by Finance exempts
     * the employee from the +20 % PPh 21 surcharge, same as a filled NPWP.
     * Acceptance is bound to the identity hash — a NIK change auto-invalidates.
     */
    public function hasTaxpayerId(): bool
    {
        if (filled($this->npwp)) {
            return true;
        }

        return $this->nik_taxpayer_accepted_hash !== null
            && $this->nik_taxpayer_accepted_hash === $this->identity_number_hash;
    }

    public function getFullNameAttribute(): ?string
    {
        return $this->user?->name;
    }

    public function getEmailAttribute(): ?string
    {
        return $this->user?->email;
    }

    /**
     * Get the indexable data array for the model.
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->user?->name,
            'email' => $this->user?->email,
            'created_at' => $this->created_at?->timestamp,
            'status' => $this->jobInformation?->status,
            'employment_type' => $this->jobInformation?->employment_type,
            'work_location' => $this->jobInformation?->work_location,
            'project_ids' => $this->getProjectIdsForSearch(),
        ];
    }

    public function getProjectIdsForSearch(): array
    {
        if (! $this->exists || ! $this->id) {
            return [];
        }

        $led = $this->ledProjects()->pluck('projects.id')->all();
        $team = $this->teamMembers()
            ->whereNull('left_at')
            ->whereHas('team.projects')
            ->with('team.projects')
            ->get()
            ->flatMap(fn ($tm) => $tm->team?->projects?->pluck('id') ?? [])
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($led, $team))));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function jobInformation()
    {
        return $this->hasOne(JobInformation::class, 'staff_member_id');
    }

    public function bankInformation()
    {
        return $this->hasOne(BankInformation::class, 'staff_member_id');
    }

    public function emergencyContacts()
    {
        return $this->hasMany(EmergencyContact::class, 'staff_member_id');
    }

    public function teamMembers()
    {
        return $this->hasMany(TeamMember::class, 'staff_member_id');
    }

    public function team()
    {
        return $this->belongsTo(Team::class, 'id', 'id')
            ->join('team_members', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.staff_member_id', $this->id);
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class, 'team_members', 'staff_member_id', 'team_id');
    }

    public function ledProjects()
    {
        return $this->hasMany(Project::class, 'project_leader_id');
    }

    public function assignedTasks()
    {
        return $this->hasMany(ProjectTask::class, 'assignee_id');
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class, 'staff_member_id');
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class, 'staff_member_id');
    }

    public function approvedLeaveRequests()
    {
        return $this->hasMany(LeaveRequest::class, 'approved_by');
    }

    public function proofReviewedLeaveRequests()
    {
        return $this->hasMany(LeaveRequest::class, 'proof_reviewed_by');
    }

    public function payrollDetails()
    {
        return $this->hasMany(PayrollDetail::class, 'staff_member_id');
    }

    public function hybridWorkSchedules()
    {
        return $this->hasMany(HybridWorkSchedule::class, 'staff_member_id');
    }

    public function hybridScheduleOverrides()
    {
        return $this->hasMany(HybridScheduleOverride::class, 'staff_member_id');
    }

    public function attendancePolicyMismatches()
    {
        return $this->hasMany(AttendancePolicyMismatch::class, 'staff_member_id');
    }

    public function payrollAdjustments()
    {
        return $this->hasMany(PayrollAdjustment::class, 'staff_member_id');
    }

    public function overtimeRecords()
    {
        return $this->hasMany(OvertimeRecord::class, 'staff_member_id');
    }
}
