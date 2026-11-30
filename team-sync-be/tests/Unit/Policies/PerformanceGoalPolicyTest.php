<?php

namespace Tests\Unit\Policies;

use App\Models\PerformanceGoal;
use App\Models\StaffMemberProfile;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Policies\PerformanceGoalPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PerformanceGoalPolicyTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('accessCases')]
    public function test_goal_abilities_require_permission_and_staff_scope(
        ?int $profileId,
        bool $canCreate,
        bool $canAssign,
        bool $isPrivileged,
        bool $allowed,
    ): void {
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRelation('staffMemberProfile', $profileId === null ? null : (new StaffMemberProfile)->forceFill(['id' => $profileId]));
        $user->shouldReceive('can')->with('goal-create-own')->andReturn($canCreate);
        $user->shouldReceive('can')->with('goal-assign-team')->andReturn($canAssign);
        $user->shouldReceive('hasAnyRole')->with(['hr', 'superadmin'])->andReturn($isPrivileged);
        $goal = new PerformanceGoal(['staff_member_id' => 42]);
        $policy = new PerformanceGoalPolicy;

        $this->assertSame($allowed, $policy->create($user, 42));
        $this->assertSame($allowed, $policy->view($user, $goal));
        $this->assertSame($allowed, $policy->update($user, $goal));
        $this->assertSame($allowed, $policy->delete($user, $goal));
    }

    public static function accessCases(): array
    {
        return [
            'owner with permission' => [42, true, false, false, true],
            'owner without permission' => [42, false, false, false, false],
            'other staff without assignment permission' => [7, true, false, false, false],
            'no profile or assignment permission' => [null, true, false, false, false],
            'privileged role with both permissions' => [null, true, true, true, true],
            'privileged role without assignment permission' => [null, true, false, true, false],
        ];
    }

    public function test_team_lead_can_access_active_members_but_not_former_members_or_other_teams(): void
    {
        Role::findOrCreate('staff', 'sanctum');
        $lead = User::factory()->create();
        $team = Team::factory()->create(['team_lead_id' => $lead->id]);
        $otherTeam = Team::factory()->create(['team_lead_id' => null]);
        $active = StaffMemberProfile::factory()->create();
        $former = StaffMemberProfile::factory()->create();
        $outside = StaffMemberProfile::factory()->create();
        TeamMember::factory()->create(['team_id' => $team->id, 'staff_member_id' => $active->id, 'left_at' => null]);
        TeamMember::factory()->create(['team_id' => $team->id, 'staff_member_id' => $former->id, 'left_at' => '2026-01-02']);
        TeamMember::factory()->create(['team_id' => $otherTeam->id, 'staff_member_id' => $outside->id, 'left_at' => null]);

        $actor = Mockery::mock(User::class)->makePartial();
        $actor->forceFill(['id' => $lead->id])->setRelation('staffMemberProfile', null);
        $actor->shouldReceive('can')->with('goal-create-own')->andReturnTrue();
        $actor->shouldReceive('can')->with('goal-assign-team')->andReturnTrue();
        $actor->shouldReceive('hasAnyRole')->with(['hr', 'superadmin'])->andReturnFalse();
        $policy = new PerformanceGoalPolicy;

        $this->assertTrue($policy->create($actor, $active->id));
        $this->assertFalse($policy->create($actor, $former->id));
        $this->assertFalse($policy->create($actor, $outside->id));
    }
}
