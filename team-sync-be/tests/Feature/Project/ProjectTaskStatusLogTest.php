<?php

namespace Tests\Feature\Project;

use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectTaskStatusLog;
use App\Models\StaffMemberProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProjectTaskStatusLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_logs_return_only_requested_task_history_newest_first_with_actor(): void
    {
        config()->set('scout.driver', null);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
        $user = User::factory()->create();
        $user->assignRole('staff');
        $profile = StaffMemberProfile::factory()->forUser($user)->create();
        $project = Project::factory()->create(['project_leader_id' => $profile->id]);
        $task = ProjectTask::factory()->create(['project_id' => $project->id, 'assignee_id' => null, 'status' => 'review']);
        $old = ProjectTaskStatusLog::create([
            'project_task_id' => $task->id, 'from_status' => 'todo', 'to_status' => 'in_progress',
            'changed_by' => $profile->id, 'reason' => 'Work started', 'changed_at' => now()->subHours(2),
        ]);
        $latest = ProjectTaskStatusLog::create([
            'project_task_id' => $task->id, 'from_status' => 'in_progress', 'to_status' => 'review',
            'changed_by' => $profile->id, 'reason' => 'Ready for review', 'changed_at' => now()->subHour(),
        ]);
        $other = ProjectTask::factory()->create(['project_id' => $project->id, 'assignee_id' => null]);
        ProjectTaskStatusLog::create([
            'project_task_id' => $other->id, 'from_status' => 'todo', 'to_status' => 'in_progress',
            'changed_by' => $profile->id, 'changed_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/project-tasks/'.$task->id.'/status-logs')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $latest->id)
            ->assertJsonPath('data.1.id', $old->id)->assertJsonPath('data.0.project_task_id', $task->id)
            ->assertJsonPath('data.0.from_status', 'in_progress')->assertJsonPath('data.0.to_status', 'review')
            ->assertJsonPath('data.0.reason', 'Ready for review')->assertJsonPath('data.0.changed_by', $profile->id)
            ->assertJsonPath('data.0.changed_by_employee.id', $profile->id);
        $this->assertSame($latest->changed_at->toISOString(), $response->json('data.0.changed_at'));
        $this->getJson('/api/v1/project-tasks/999999/status-logs')->assertNotFound();

        $outsider = User::factory()->create();
        $outsider->assignRole('staff');
        StaffMemberProfile::factory()->forUser($outsider)->create();
        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/project-tasks/'.$task->id.'/status-logs')->assertForbidden()->assertJsonPath('data', null);

        $manager = User::factory()->create();
        $manager->assignRole('manager');
        Sanctum::actingAs($manager);
        $this->getJson('/api/v1/project-tasks/'.$task->id.'/status-logs')->assertOk()->assertJsonPath('data.0.id', $latest->id);
    }

    public function test_status_log_endpoint_requires_authentication_and_task_permission(): void
    {
        config()->set('scout.driver', null);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
        $task = ProjectTask::factory()->create(['assignee_id' => null]);
        $this->getJson('/api/v1/project-tasks/'.$task->id.'/status-logs')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/project-tasks/'.$task->id.'/status-logs')->assertForbidden();
    }
}
