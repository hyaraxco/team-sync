<?php

namespace Tests\Unit\Policies;

use App\Models\StaffMemberProfile;
use App\Models\User;
use App\Policies\StaffMemberProfilePolicy;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StaffMemberProfilePolicyTest extends TestCase
{
    #[DataProvider('createCases')]
    public function test_create_checks_permission_and_restricts_role_assignment(bool $canCreate, bool $isSuperadmin, array $roles, bool $allowed): void
    {
        $actor = Mockery::mock(User::class);
        $actor->shouldReceive('hasPermissionTo')->with('staff-member-create')->andReturn($canCreate);
        $actor->shouldReceive('hasRole')->with('superadmin')->andReturn($isSuperadmin);

        $this->assertSame($allowed, (new StaffMemberProfilePolicy)->create($actor, ['roles' => $roles])->allowed());
    }

    public static function createCases(): array
    {
        return [
            'permitted HR can create staff' => [true, false, ['staff'], true],
            'missing permission' => [false, false, ['staff'], false],
            'HR cannot create a privileged account' => [true, false, ['superadmin'], false],
            'malformed role is denied' => [true, false, [null], false],
            'superadmin can create another privileged account' => [true, true, ['finance'], true],
        ];
    }

    public function test_editor_cannot_change_credentials_of_another_privileged_account(): void
    {
        $actor = Mockery::mock(User::class)->makePartial();
        $actor->forceFill(['id' => 10]);
        $actor->shouldReceive('hasPermissionTo')->with('staff-member-edit')->andReturnTrue();
        $actor->shouldReceive('hasRole')->with('superadmin')->andReturnFalse();
        $target = (new User)->forceFill(['id' => 20, 'email' => 'finance@example.test']);
        $target->setRelation('roles', collect([(object) ['name' => 'finance']]));
        $profile = (new StaffMemberProfile)->setRelation('user', $target);
        $policy = new StaffMemberProfilePolicy;

        $this->assertTrue($policy->update($actor, $profile, ['email' => $target->email])->allowed());
        $this->assertTrue($policy->update($actor, $profile, ['email' => 'changed@example.test'])->denied());
        $this->assertTrue($policy->update($actor, $profile, ['password' => 'replacement'])->denied());
        $this->assertTrue($policy->update($actor, $profile, ['roles' => ['staff']])->denied());
    }

    #[DataProvider('permissionCases')]
    public function test_profile_administration_abilities_require_their_own_permission(bool $permitted): void
    {
        $actor = Mockery::mock(User::class);
        $actor->shouldReceive('hasPermissionTo')->with('staff-member-delete')->andReturn($permitted);
        $actor->shouldReceive('hasPermissionTo')->with('staff-member-statistic')->andReturn(! $permitted);
        $policy = new StaffMemberProfilePolicy;

        $this->assertSame($permitted, $policy->delete($actor, new StaffMemberProfile)->allowed());
        $this->assertSame(! $permitted, $policy->viewStatistics($actor)->allowed());
    }

    public static function permissionCases(): array
    {
        return ['delete only' => [true], 'statistics only' => [false]];
    }
}
