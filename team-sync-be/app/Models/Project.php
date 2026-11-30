<?php

namespace App\Models;

use App\Enums\ProjectStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'type',
        'priority',
        'status',
        'start_date',
        'end_date',
        'description',
        'photo',
        'budget',
        'client_name',
        'client_contact',
        'project_leader_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $project) {
            if ($project->isDirty('status')) {
                $project->completed_at = $project->status === ProjectStatus::COMPLETED->value ? now() : null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'budget' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    public function scopeSearch($query, $search)
    {
        return $query->where('name', 'like', '%'.$search.'%');
    }

    public function projectLeader()
    {
        return $this->belongsTo(StaffMemberProfile::class, 'project_leader_id');
    }

    // Alias for projectLeader for backward compatibility
    public function leader()
    {
        return $this->projectLeader();
    }

    public function projectTeams()
    {
        return $this->hasMany(ProjectTeam::class);
    }

    public function teams()
    {
        return $this->belongsToMany(Team::class, 'project_teams', 'project_id', 'team_id')
            ->withPivot('assigned_at');
    }

    public function tasks()
    {
        return $this->hasMany(ProjectTask::class);
    }
}
