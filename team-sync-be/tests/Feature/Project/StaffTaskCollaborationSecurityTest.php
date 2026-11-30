<?php

namespace Tests\Feature\Project;

use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectTaskAttachment;
use App\Models\ProjectTaskComment;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffTaskCollaborationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $staffUser;

    private User $otherStaffUser;

    private User $managerUser;

    private User $superadminUser;

    private StaffMemberProfile $staffProfile;

    private StaffMemberProfile $otherStaffProfile;

    private StaffMemberProfile $managerProfile;

    private Project $project;

    private ProjectTask $task;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // Create permissions
        $permissions = [
            'task-list', 'task-create', 'task-edit', 'task-delete',
            'project-list', 'project-create', 'project-edit', 'project-delete',
        ];
        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'sanctum']);
        }

        // Create roles
        $staffRole = Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'sanctum']);
        $managerRole = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'sanctum']);
        $superadminRole = Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'sanctum']);

        $staffRole->syncPermissions(['task-list', 'task-edit']);
        $managerRole->syncPermissions(['task-list', 'project-list', 'project-create', 'project-edit', 'project-delete']);
        $superadminRole->syncPermissions(['task-list']);

        // Create users
        $this->staffUser = User::factory()->create();
        $this->staffUser->assignRole('staff');

        $this->otherStaffUser = User::factory()->create();
        $this->otherStaffUser->assignRole('staff');

        $this->managerUser = User::factory()->create();
        $this->managerUser->assignRole('manager');

        $this->superadminUser = User::factory()->create();
        $this->superadminUser->assignRole('superadmin');

        // Create profiles
        $this->staffProfile = StaffMemberProfile::factory()->create(['user_id' => $this->staffUser->id]);
        $this->otherStaffProfile = StaffMemberProfile::factory()->create(['user_id' => $this->otherStaffUser->id]);
        $this->managerProfile = StaffMemberProfile::factory()->create(['user_id' => $this->managerUser->id]);

        // Create team and project
        $this->team = Team::factory()->create();
        $this->project = Project::factory()->create([
            'project_leader_id' => $this->managerProfile->id,
        ]);
        $this->project->teams()->attach($this->team->id);

        // Both staff are team members
        TeamMember::create([
            'team_id' => $this->team->id,
            'staff_member_id' => $this->staffProfile->id,
            'joined_at' => now(),
        ]);
        TeamMember::create([
            'team_id' => $this->team->id,
            'staff_member_id' => $this->otherStaffProfile->id,
            'joined_at' => now(),
        ]);

        // Create task assigned to staffUser
        $this->task = ProjectTask::factory()->create([
            'project_id' => $this->project->id,
            'assignee_id' => $this->staffProfile->id,
            'status' => 'in_progress',
            'due_date' => now()->addDays(7)->format('Y-m-d'),
        ]);
    }

    private function storedAttachment(?StaffMemberProfile $owner = null): ProjectTaskAttachment
    {
        $path = 'task-attachments/deliverable.pdf';
        Storage::disk('public')->put($path, 'Retained deliverable');

        return ProjectTaskAttachment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => ($owner ?? $this->staffProfile)->id,
            'file_name' => 'deliverable.pdf',
            'file_path' => $path,
            'file_size' => 20,
            'mime_type' => 'application/pdf',
        ]);
    }

    // ─── Comment Ownership ──────────────────────────────────────────────

    public function test_staff_cannot_update_other_users_comment(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->otherStaffProfile->id,
            'comment' => 'Original comment by other staff',
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->putJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}", [
                'comment' => 'Hijacked comment',
            ]);

        $response->assertStatus(403);
        $response->assertJson(['message' => 'You can only edit your own comments.']);
    }

    public function test_staff_can_update_own_comment(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'comment' => 'My original comment',
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->putJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}", [
                'comment' => 'My updated comment',
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('project_task_comments', [
            'id' => $comment->id,
            'comment' => 'My updated comment',
        ]);
    }

    public function test_staff_cannot_delete_other_users_comment(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->otherStaffProfile->id,
            'comment' => 'Other staff comment',
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}");

        $response->assertStatus(403);
        $response->assertJson(['message' => 'You can only delete your own comments.']);
    }

    public function test_staff_can_delete_own_comment(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'comment' => 'My comment to delete',
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}");

        $response->assertStatus(200);
    }

    public function test_manager_can_update_any_comment(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'comment' => 'Staff comment',
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}", [
                'comment' => 'Manager edited this',
            ]);

        $response->assertStatus(200);
    }

    public function test_manager_can_delete_any_comment(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'comment' => 'Staff comment to be deleted by manager',
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}");

        $response->assertStatus(200);
    }

    public function test_superadmin_can_moderate_other_users_comments_without_an_employee_profile(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'comment' => 'Staff comment',
        ]);

        $this->actingAs($this->superadminUser, 'sanctum')
            ->putJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}", [
                'comment' => 'Moderated comment',
            ])
            ->assertOk()
            ->assertJsonPath('data.comment', 'Moderated comment');

        $this->assertDatabaseHas('project_task_comments', [
            'id' => $comment->id,
            'comment' => 'Moderated comment',
            'deleted_at' => null,
        ]);

        $this->deleteJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}")
            ->assertOk();

        $this->assertSoftDeleted($comment);
    }

    // ─── Attachment Ownership ───────────────────────────────────────────

    public function test_staff_cannot_delete_other_users_attachment(): void
    {
        $attachment = ProjectTaskAttachment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->otherStaffProfile->id,
            'file_name' => 'other_file.pdf',
            'file_path' => 'attachments/other_file.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}");

        $response->assertStatus(403);
        $response->assertJson(['message' => 'You can only delete your own attachments.']);
    }

    public function test_staff_can_delete_own_attachment(): void
    {
        $attachment = ProjectTaskAttachment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'file_name' => 'my_file.pdf',
            'file_path' => 'attachments/my_file.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}");

        $response->assertStatus(200);
    }

    public function test_manager_can_delete_any_attachment(): void
    {
        $attachment = $this->storedAttachment();

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}");

        $response->assertStatus(200);
        $this->assertSoftDeleted($attachment);
        Storage::disk('public')->assertMissing($attachment->file_path);
    }

    public function test_superadmin_can_delete_other_users_attachment_on_an_active_task(): void
    {
        $attachment = $this->storedAttachment();

        $this->actingAs($this->superadminUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}")
            ->assertOk();

        $this->assertSoftDeleted($attachment);
        Storage::disk('public')->assertMissing($attachment->file_path);
    }

    #[DataProvider('terminalTaskRoles')]
    public function test_terminal_task_attachment_deletion_preserves_row_and_file(string $status, string $role): void
    {
        $this->task->update(['status' => $status]);
        $attachment = $this->storedAttachment();
        $actor = match ($role) {
            'staff' => $this->staffUser,
            'manager' => $this->managerUser,
            'superadmin' => $this->superadminUser,
            default => User::factory()->create()->assignRole(
                Role::firstOrCreate(['name' => $role, 'guard_name' => 'sanctum'])
                    ->givePermissionTo('task-list')
            ),
        };

        $this->actingAs($actor, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}")
            ->assertForbidden()
            ->assertJsonPath('message', 'Attachments cannot be deleted from completed or cancelled tasks.');

        $this->assertDatabaseHas('project_task_attachments', [
            'id' => $attachment->id,
            'file_path' => $attachment->file_path,
            'deleted_at' => null,
        ]);
        Storage::disk('public')->assertExists($attachment->file_path);
        $this->assertSame('Retained deliverable', Storage::disk('public')->get($attachment->file_path));
    }

    public static function terminalTaskRoles(): array
    {
        $cases = [];
        foreach (['done', 'cancelled'] as $status) {
            foreach (['staff', 'manager', 'superadmin', 'hr', 'finance'] as $role) {
                $cases["{$status} {$role}"] = [$status, $role];
            }
        }

        return $cases;
    }

    #[DataProvider('nonCollaborativeStatuses')]
    public function test_staff_cannot_delete_own_attachment_when_collaboration_is_locked(string $status): void
    {
        $this->task->update(['status' => $status, 'needs_revision' => false]);
        $attachment = $this->storedAttachment();

        $this->actingAs($this->staffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}")
            ->assertForbidden()
            ->assertJsonPath('message', 'You can only add comments/attachments when working on the task.');

        $this->assertDatabaseHas('project_task_attachments', ['id' => $attachment->id, 'deleted_at' => null]);
        Storage::disk('public')->assertExists($attachment->file_path);
    }

    public static function nonCollaborativeStatuses(): array
    {
        return [['todo'], ['review'], ['rejected']];
    }

    public function test_nonassignee_cannot_delete_their_attachment_on_an_active_task(): void
    {
        $attachment = $this->storedAttachment($this->otherStaffProfile);

        $this->actingAs($this->otherStaffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}")
            ->assertForbidden()
            ->assertJsonPath('message', 'You can only collaborate on your own assigned tasks.');

        $this->assertDatabaseHas('project_task_attachments', ['id' => $attachment->id, 'deleted_at' => null]);
        Storage::disk('public')->assertExists($attachment->file_path);
    }

    public function test_staff_can_delete_own_attachment_when_revising_a_rejected_task(): void
    {
        $this->task->update(['status' => 'rejected', 'needs_revision' => true]);
        $attachment = $this->storedAttachment();

        $this->actingAs($this->staffUser, 'sanctum')
            ->deleteJson("/api/v1/project-tasks/{$this->task->id}/attachments/{$attachment->id}")
            ->assertOk();

        $this->assertSoftDeleted($attachment);
        Storage::disk('public')->assertMissing($attachment->file_path);
    }

    // ─── Task Status Lock ───────────────────────────────────────────────

    public function test_staff_cannot_comment_on_review_status_task(): void
    {
        $this->task->update(['status' => 'review']);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->postJson("/api/v1/project-tasks/{$this->task->id}/comments", [
                'comment' => 'Trying to comment on review task',
            ]);

        $response->assertStatus(403);
    }

    public function test_staff_cannot_update_comment_on_review_status_task(): void
    {
        $comment = ProjectTaskComment::create([
            'project_task_id' => $this->task->id,
            'staff_member_id' => $this->staffProfile->id,
            'comment' => 'My comment',
        ]);

        $this->task->update(['status' => 'review']);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->putJson("/api/v1/project-tasks/{$this->task->id}/comments/{$comment->id}", [
                'comment' => 'Trying to update on review task',
            ]);

        $response->assertStatus(403);
    }

    // ─── Task Show Policy ───────────────────────────────────────────────

    public function test_staff_cannot_view_task_from_non_member_project(): void
    {
        $otherTeam = Team::factory()->create();
        $otherProject = Project::factory()->create([
            'project_leader_id' => $this->managerProfile->id,
        ]);
        $otherProject->teams()->attach($otherTeam->id);

        $otherTask = ProjectTask::factory()->create([
            'project_id' => $otherProject->id,
            'assignee_id' => $this->otherStaffProfile->id,
            'status' => 'todo',
            'due_date' => now()->addDays(7)->format('Y-m-d'),
        ]);

        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson("/api/v1/project-tasks/{$otherTask->id}");

        $response->assertStatus(403);
    }

    public function test_staff_can_view_task_from_own_project(): void
    {
        $response = $this->actingAs($this->staffUser, 'sanctum')
            ->getJson("/api/v1/project-tasks/{$this->task->id}");

        $response->assertStatus(200);
    }
}
