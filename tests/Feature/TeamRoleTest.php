<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\Exceptions\RoleDoesNotExist;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\TestCase;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class TeamRoleTest extends TestCase
{
    protected function setUpInCoroutine(): void
    {
        (new AclSeeder)->run();
    }

    /**
     * Get the permissions a team's role allows and denies, by name, or null when the team has no role.
     *
     * @return null|array{allowed: list<string>, denied: list<string>}
     */
    protected function teamRole(AclTeam $team): ?array
    {
        $role = Role::query()->where('name', Teams::roleName($team))->first();

        if ($role === null) {
            return null;
        }

        $rows = DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('role_has_permissions.role_id', $role->id)
            ->orderBy('permissions.name')
            ->get(['permissions.name', 'role_has_permissions.is_denied']);

        return [
            'allowed' => $rows->reject(fn (object $row) => $row->is_denied)->pluck('name')->values()->all(),
            'denied' => $rows->filter(fn (object $row) => $row->is_denied)->pluck('name')->values()->all(),
        ];
    }

    protected function roleCount(): int
    {
        return Role::query()->where('name', 'like', Teams::ROLE_PREFIX . '%')->count();
    }

    public function testATeamRoleHasThePermissionsOfTheRolesTheTeamHoldsAndInherits(): void
    {
        $base = AclTeam::create(['name' => 'Base']);
        $base->syncTeamRoles(['editor']);

        $lead = AclTeam::create(['name' => 'Lead', 'inherit_id' => $base->id]);
        $lead->syncTeamRoles(['viewer']);

        $this->assertSame(['allowed' => ['articles.edit'], 'denied' => []], $this->teamRole($base));
        $this->assertSame(['allowed' => ['articles.edit', 'articles.view'], 'denied' => []], $this->teamRole($lead));
        $this->assertSame('acl-team:' . $base->id, Teams::roleName($base));

        $role = Role::query()->where('name', Teams::roleName($base))->firstOrFail();
        $this->assertNull($role->team_id);
        $this->assertSame('web', $role->guard_name);
    }

    public function testATeamThatInheritsATeamHasItsRoleFromTheStart(): void
    {
        $base = AclTeam::create(['name' => 'Base']);
        $base->syncTeamRoles(['viewer']);

        $child = AclTeam::create(['name' => 'Child', 'inherit_id' => $base->id]);

        $this->assertSame(['allowed' => ['articles.view'], 'denied' => []], $this->teamRole($child));
        $this->assertNull($this->teamRole(AclTeam::create(['name' => 'Alone'])));
    }

    public function testAPermissionADeniedByAHeldRoleIsDeniedOnTheTeamRole(): void
    {
        $base = AclTeam::create(['name' => 'Base']);
        $base->syncTeamRoles(['restricted']);

        $lead = AclTeam::create(['name' => 'Lead', 'inherit_id' => $base->id]);
        $lead->syncTeamRoles(['manager']);

        $this->assertSame('articles.delete', $this->teamRole($base)['denied'][0]);
        $this->assertNotContains('articles.delete', $this->teamRole($base)['allowed']);

        // Manager allows articles.*, which the inherited role's denial still wins over.
        $this->assertSame(['articles.delete'], $this->teamRole($lead)['denied']);
        $this->assertNotContains('articles.delete', $this->teamRole($lead)['allowed']);
    }

    public function testChangingARolesPermissionsUpdatesTheTeamsThatHoldOrInheritItAndNoOther(): void
    {
        $base = AclTeam::create(['name' => 'Base']);
        $base->syncTeamRoles(['editor']);
        $lead = AclTeam::create(['name' => 'Lead', 'inherit_id' => $base->id]);
        $other = AclTeam::create(['name' => 'Other']);
        $other->syncTeamRoles(['viewer']);

        $editor = Role::query()->where('name', 'editor')->firstOrFail();

        $editor->syncPermissionEffects(allowed: ['articles.edit', 'articles.view']);

        $this->assertSame(['articles.edit', 'articles.view'], $this->teamRole($base)['allowed']);
        $this->assertSame(['articles.edit', 'articles.view'], $this->teamRole($lead)['allowed']);
        $this->assertSame(['articles.view'], $this->teamRole($other)['allowed']);

        $editor->syncPermissionEffects(allowed: ['articles.view']);

        $this->assertSame(['articles.view'], $this->teamRole($base)['allowed']);
        $this->assertSame(['articles.view'], $this->teamRole($lead)['allowed']);
        $this->assertSame(['articles.view'], $this->teamRole($other)['allowed']);
    }

    public function testDeletingAHeldRoleRemovesItsPermissionsFromTheTeamRoles(): void
    {
        $base = AclTeam::create(['name' => 'Base']);
        $base->syncTeamRoles(['editor', 'viewer']);
        $lead = AclTeam::create(['name' => 'Lead', 'inherit_id' => $base->id]);

        Role::query()->where('name', 'editor')->firstOrFail()->delete();

        $this->assertSame(['articles.view'], $this->teamRole($base)['allowed']);
        $this->assertSame(['articles.view'], $this->teamRole($lead)['allowed']);

        // A role no team holds changes no team role.
        Role::query()->where('name', 'member')->firstOrFail()->delete();
        $this->assertSame(['articles.view'], $this->teamRole($base)['allowed']);
    }

    public function testATeamThatLosesItsRolesKeepsAnEmptyRole(): void
    {
        $team = AclTeam::create(['name' => 'Ops']);
        $team->syncTeamRoles(['editor']);

        $team->syncTeamRoles([]);

        $this->assertSame(['allowed' => [], 'denied' => []], $this->teamRole($team));
        $this->assertSame(1, $this->roleCount());
    }

    public function testChangingTheInheritedTeamRewritesTheTeamAndTheTeamsBelow(): void
    {
        $first = AclTeam::create(['name' => 'First']);
        $first->syncTeamRoles(['viewer']);
        $second = AclTeam::create(['name' => 'Second']);
        $second->syncTeamRoles(['editor']);

        $lead = AclTeam::create(['name' => 'Lead', 'inherit_id' => $first->id]);
        $below = AclTeam::create(['name' => 'Below', 'inherit_id' => $lead->id]);

        $this->assertSame(['articles.view'], $this->teamRole($below)['allowed']);

        $lead->update(['inherit_id' => $second->id]);

        $this->assertSame(['articles.edit'], $this->teamRole($lead)['allowed']);
        $this->assertSame(['articles.edit'], $this->teamRole($below)['allowed']);
        $this->assertSame(['articles.view'], $this->teamRole($first)['allowed']);
    }

    public function testRenamingATeamWritesNoRoleAndDeletingItDeletesItsRoles(): void
    {
        $team = AclTeam::create(['name' => 'Ops']);
        $team->syncTeamRoles(['editor']);
        $role = Role::query()->where('name', Teams::roleName($team))->firstOrFail();

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $team->update(['name' => 'Operations']);

        $this->assertSame([], array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"roles"') || str_contains($sql, 'role_has_permissions'))));
        $this->assertSame($role->id, Role::query()->where('name', Teams::roleName($team))->value('id'));

        $other = AclTeam::create(['name' => 'Other']);
        $other->syncTeamRoles(['viewer']);

        $team->delete();

        $this->assertNull($this->teamRole($team));
        $this->assertNotNull($this->teamRole($other));
        $this->assertSame(1, $this->roleCount());
    }

    public function testRewritingATeamRoleCostsTheSameForOneMemberAndFifty(): void
    {
        $few = AclTeam::create(['name' => 'Few']);
        $few->syncTeamRoles(['viewer']);
        $many = AclTeam::create(['name' => 'Many']);
        $many->syncTeamRoles(['viewer']);

        $few->addUser(User::factory()->create());

        foreach (User::factory()->count(50)->create() as $user) {
            $many->addUser($user);
        }

        $count = function (AclTeam $team): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                ++$queries;
            });

            $team->syncTeamRoles(['editor']);

            return $queries;
        };

        $this->assertSame($count($few), $count($many));
    }

    public function testTeamRolesAreLeftOutOfTheRoleApiAndTheSeedersPruning(): void
    {
        $admins = AclTeam::create(['name' => 'Admins']);
        $admins->syncTeamRoles(['manager']);
        $user = User::factory()->create();
        $admins->addUser($user);

        $role = Role::query()->where('name', Teams::roleName($admins))->firstOrFail();

        $this->actingAs($user);

        $names = $this->getJson('acl/roles')->assertOk()->json('data.*.name');
        $this->assertNotContains($role->name, $names);
        $this->assertContains('manager', $names);

        $this->getJson("acl/roles/{$role->id}")->assertNotFound();
        $this->putJson("acl/roles/{$role->id}", ['name' => 'mine'])->assertNotFound();
        $this->putJson("acl/roles/{$role->id}/permissions", ['allowed' => []])->assertNotFound();
        $this->deleteJson("acl/roles/{$role->id}")->assertNotFound();
        $this->putJson("acl/teams/{$admins->id}/roles", ['roles' => [$role->name]])->assertUnprocessable();

        (new AclSeeder)->run();

        $this->assertNotNull($this->teamRole($admins));
    }

    public function testASyncCannotHoldATeamRole(): void
    {
        $team = AclTeam::create(['name' => 'Ops']);
        $team->syncTeamRoles(['editor']);

        $this->expectException(RoleDoesNotExist::class);

        AclTeam::create(['name' => 'Other'])->syncTeamRoles([Teams::roleName($team)]);
    }

    public function testNoPermissionsTeamIsLeftSelectedAfterARewrite(): void
    {
        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(7);

        $team = AclTeam::create(['name' => 'Ops']);
        $team->syncTeamRoles(['editor']);

        $this->assertSame(7, $registrar->getPermissionsTeamId());
    }
}
