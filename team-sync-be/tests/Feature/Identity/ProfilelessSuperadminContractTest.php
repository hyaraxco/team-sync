<?php

namespace Tests\Feature\Identity;

use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Contract for the profileless bootstrap-created system account (q07.2 / q07.12).
 *
 * Bootstrap creates a user and assigns the superadmin role; it never creates a
 * StaffMemberProfile. These tests build exactly that account and assert the
 * documented outcomes. Employee fixtures are separate and never linked to it.
 *
 * Review-list regression coverage for the same account shape lives in
 * tests/Feature/Performance/ReviewListWithoutStaffProfileTest.php and is not
 * repeated here.
 */
class ProfilelessSuperadminContractTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleSeeder::class,
            PermissionSeeder::class,
            RolePermissionSeeder::class,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Bootstrap shape: user + role only.
        $this->superadmin = User::factory()->create();
        $this->superadmin->syncRoles(['superadmin']);
    }

    public function test_bootstrap_superadmin_has_no_staff_member_profile(): void
    {
        expect($this->superadmin->staffMemberProfile)->toBeNull();

        $this->assertDatabaseMissing('staff_member_profiles', [
            'user_id' => $this->superadmin->id,
        ]);
    }

    public function test_me_returns_role_permissions_null_profile_and_default_timezone(): void
    {
        Sanctum::actingAs($this->superadmin);

        $response = $this->getJson('/api/v1/me')->assertOk();

        expect($response->json('data.employee_profile'))->toBeNull()
            ->and($response->json('data.company_timezone'))->toBe('Asia/Jakarta')
            ->and($response->json('data.roles'))->toContain('superadmin')
            ->and($response->json('data.permissions'))->toContain('project-create')
            ->and($response->json('data.permissions'))->toContain('task-list');
    }

    public function test_me_does_not_fabricate_employee_identity(): void
    {
        Sanctum::actingAs($this->superadmin);

        $data = $this->getJson('/api/v1/me')->assertOk()->json('data');

        expect($data)->toHaveKey('employee_profile')
            ->and($data['employee_profile'])->toBeNull()
            ->and($data)->not->toHaveKey('employee_profile.id')
            ->and($data)->not->toHaveKey('employee_profile.user_id');
    }

    public function test_profile_dependent_endpoints_return_documented_404(): void
    {
        Sanctum::actingAs($this->superadmin);

        $endpoints = [
            '/api/v1/my-profile',
            '/api/v1/my-team',
            '/api/v1/my-team/members',
            '/api/v1/my-team/projects',
            '/api/v1/my-payslips',
            '/api/v1/my-leave-balances',
            '/api/v1/my-upcoming-cuti-bersama',
            '/api/v1/my-hybrid-schedule',
            '/api/v1/my-hybrid-overrides',
            '/api/v1/overtime/my-overtime',
        ];

        foreach ($endpoints as $endpoint) {
            $response = $this->getJson($endpoint)->assertNotFound();

            // Hybrid schedule/override endpoints answer with a bare {message}
            // envelope instead of ResponseHelper's {success,message,data}.
            $this->assertTrue(
                $response->json('success') === false || is_string($response->json('message')),
                "{$endpoint} did not return a documented 404 envelope"
            );
        }
    }

    public function test_profile_dependent_endpoints_return_empty_or_zero(): void
    {
        Sanctum::actingAs($this->superadmin);

        $endpoints = [
            '/api/v1/my-attendances',
            '/api/v1/my-attendance-statistics',
            '/api/v1/my-leave-requests',
            '/api/v1/my-attendance-corrections',
            '/api/v1/dashboard/my-statistics',
            '/api/v1/performance/goals/my-goals',
            '/api/v1/performance/feedback/received',
        ];

        foreach ($endpoints as $endpoint) {
            $this->getJson($endpoint)
                ->assertOk()
                ->assertJsonPath('success', true);
        }
    }

    public function test_profile_scoped_payloads_are_empty_not_synthesized(): void
    {
        Sanctum::actingAs($this->superadmin);

        expect($this->getJson('/api/v1/my-attendances')->json('data'))->toBe([])
            ->and($this->getJson('/api/v1/my-leave-requests')->json('data'))->toBe([])
            ->and($this->getJson('/api/v1/my-attendance-corrections')->json('data'))->toBe([])
            ->and($this->getJson('/api/v1/performance/goals/my-goals')->json('data.data'))->toBe([])
            ->and($this->getJson('/api/v1/performance/goals/my-goals')->json('data.total'))->toBe(0)
            ->and($this->getJson('/api/v1/performance/feedback/received')->json('data.total'))->toBe(0);

        foreach ([
            $this->getJson('/api/v1/my-attendance-statistics')->json('data'),
            $this->getJson('/api/v1/dashboard/my-statistics')->json('data'),
        ] as $statistics) {
            expect($statistics)->toMatchArray([
                'total_days' => 0,
                'present_days' => 0,
                'sick_days' => 0,
                'absent_days' => 0,
                'avg_hours' => 0,
                'leave_balance' => 0,
            ]);
        }
    }

    public function test_project_membership_bypass_is_separate_from_task_policy(): void
    {
        $leaderProfile = StaffMemberProfile::factory()->create();
        $project = Project::factory()->create(['project_leader_id' => $leaderProfile->id]);
        $task = ProjectTask::factory()->create([
            'project_id' => $project->id,
            'assignee_id' => $leaderProfile->id,
            'status' => 'todo',
        ]);
        $originalName = $task->name;

        Sanctum::actingAs($this->superadmin);

        // EnsureProjectMembership bypasses manager/hr/superadmin: reads succeed.
        $this->getJson("/api/v1/projects/{$project->id}/tasks")->assertOk();
        $this->getJson("/api/v1/projects/{$project->id}/members")->assertOk();

        // ProjectTaskPolicy still requires a StaffMemberProfile for writes.
        $this->postJson('/api/v1/project-tasks', [
            'project_id' => $project->id,
            'name' => 'Profileless write attempt',
            'priority' => 'medium',
            'status' => 'todo',
        ])->assertForbidden()
            ->assertJsonPath('message', 'Your account is not linked to an employee profile.');

        $this->putJson("/api/v1/project-tasks/{$task->id}", ['name' => 'Changed by profileless'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is not linked to an employee profile.');

        $this->postJson("/api/v1/project-tasks/{$task->id}/comments", ['comment' => 'Profileless comment'])
            ->assertForbidden();

        $this->assertSame($originalName, $task->fresh()->name);
        $this->assertDatabaseMissing('project_task_comments', [
            'project_task_id' => $task->id,
            'comment' => 'Profileless comment',
        ]);
    }

    public function test_membership_denial_for_profileless_non_privileged_account(): void
    {
        $leaderProfile = StaffMemberProfile::factory()->create();
        $project = Project::factory()->create(['project_leader_id' => $leaderProfile->id]);

        $plainUser = User::factory()->create();
        $plainUser->givePermissionTo('task-list');

        Sanctum::actingAs($plainUser);

        // Membership check denies first; task policy is never the reason.
        $this->getJson("/api/v1/projects/{$project->id}/tasks")
            ->assertForbidden()
            ->assertJsonPath('message', 'Forbidden');
    }

    public function test_role_authorized_actions_still_work_without_a_profile(): void
    {
        $team = Team::factory()->create();

        Sanctum::actingAs($this->superadmin);

        $this->getJson('/api/v1/projects')->assertOk();
        $this->getJson('/api/v1/staff-members')->assertOk();
        $this->getJson('/api/v1/teams')->assertOk();
        $this->getJson("/api/v1/teams/{$team->id}")->assertOk();
        $this->getJson('/api/v1/meetings')->assertOk();
        $this->getJson('/api/v1/leave-requests')->assertOk();
    }
}
