<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Access\TeamRoles;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class TeamTest extends TestCase
{
    protected function setUpInCoroutine(): void
    {
        (new AclSeeder)->run();
    }

    /**
     * @param list<string> $roles
     */
    protected function team(string $name, array $roles = []): AclTeam
    {
        $team = AclTeam::create(['name' => $name]);
        $team->syncTeamRoles($roles);

        return $team;
    }

    public function testWithoutTenantsNoPermissionPartitionIsConfigured(): void
    {
        $this->assertFalse(PermissionRegistrar::partitioningEnabled());
    }

    public function testMembersHoldTheTeamsRoles(): void
    {
        $ops = $this->team('Ops', ['editor']);
        $user = User::factory()->create();

        $ops->addUser($user);

        $this->assertSame(['editor'], $this->rolesOf($user, $ops));
        $this->assertSame([$user->id], $ops->memberKeys());

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        $this->assertTrue(User::find($user->id)->can('articles.edit'));
        $this->assertFalse(User::find($user->id)->can('articles.delete'));
    }

    public function testChecksSeeOnlyTheCurrentTeamsRoles(): void
    {
        $ops = $this->team('Ops', ['editor']);
        $other = $this->team('Other', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);

        $this->assertSame([], $this->rolesOf($user, $other));
    }

    public function testRemovingAUserTakesTheTeamsRolesAway(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);
        $ops->removeUser($user);

        $this->assertSame([], $this->rolesOf($user, $ops));
        $this->assertSame([], $ops->memberKeys());
    }

    public function testAUserIsInOneTeamPerTenant(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $sales = $this->team('Sales', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);

        try {
            $sales->addUser($user);
            $this->fail('A second team in the tenant was accepted.');
        } catch (UserAlreadyInTeam) {
        }

        $ops->removeUser($user);
        $sales->addUser($user);

        $this->assertSame(['viewer'], $this->rolesOf($user, $sales));
    }

    public function testAddingAUserAgainKeepsTheTeam(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);
        $ops->addUser($user);

        $this->assertSame(['viewer'], $this->rolesOf($user, $ops));
    }

    public function testTheSignupTeamHoldsAPermissionlessMemberRole(): void
    {
        $signup = $this->team('signup', ['member']);
        $user = User::factory()->create();

        $signup->addUser($user);

        $this->assertSame(['member'], $this->rolesOf($user, $signup));

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        $this->assertFalse(User::find($user->id)->can('articles.view'));
    }

    public function testATeamWithoutRolesGivesNone(): void
    {
        $ops = $this->team('Ops', ['restricted']);
        $user = User::factory()->create();

        $ops->addUser($user);

        $this->assertSame(['restricted'], $ops->ownRoleNames());
        $this->assertSame(['restricted'], $this->rolesOf($user, $ops));
        $this->assertSame([], $this->app->make(TeamRoles::class)->rolesFor($this->team('Empty')));
    }

    public function testChangingTheTeamsRolesWritesNoMemberRowAndIsSeenAtOnce(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);

        $rows = DB::table('model_has_roles')->get()->all();

        $ops->syncTeamRoles(['editor']);

        $this->assertEquals($rows, DB::table('model_has_roles')->get()->all());
        $this->assertSame(['editor'], $ops->ownRoleNames());

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        $this->assertTrue(User::find($user->id)->can('articles.edit'));
        $this->assertFalse(User::find($user->id)->can('articles.view'));

        $ops->syncTeamRoles(['restricted']);

        $this->assertTrue(User::find($user->id)->can('articles.view'));
        $this->assertFalse(User::find($user->id)->can('articles.delete'));
    }

    public function testDeletingATeamReleasesItsMembers(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);
        $ops->delete();

        $this->assertSame([], $this->rolesOf($user, $ops));
        $this->assertSame(0, \Hypervel\Support\Facades\DB::table('model_has_roles')->count());
    }

    public function testDeletingATeamRunsTheSameQueriesWhateverItsMemberCount(): void
    {
        $queries = function (int $members): int {
            $team = $this->team("Team {$members}", ['viewer']);

            User::factory()->count($members)->create()->each(fn (User $user) => $team->addUser($user));

            $count = 0;
            DB::listen(function () use (&$count): void {
                ++$count;
            });

            $team->delete();

            return $count;
        };

        $this->assertSame($queries(1), $queries(4));
    }

    public function testDeletingATeamRemovesTheRolesOfMembersThatNoLongerResolve(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);
        DB::table($user->getTable())->delete();
        $ops->delete();

        $this->assertSame(0, DB::table('model_has_roles')->count());
    }

    public function testARequestRunsNoWriteQuery(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $writes += preg_match('/^(insert|delete|update)/', $query->sql);
        });

        $this->nextRequest($user);
        $this->nextRequest($user);

        $this->assertSame(0, $writes);
        // Without workspaces the permissions team is not the package's to set.
        $this->assertNull($this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());
    }

    public function testAnUnrelatedRoleAndPermissionSurviveEveryTeamChange(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $other = $this->team('Other', ['editor']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(Workspace::HOME);
        $user->assignRole('member');
        $user->givePermissionTo('articles.delete');

        $ops->syncTeamRoles(['restricted']);
        $ops->removeUser($user);
        $other->addUser($user);
        $other->removeUser($user);

        $registrar->setPermissionsTeamId(Workspace::HOME);
        $fresh = User::find($user->id);

        $this->assertTrue($fresh->hasRole('member'));
        $this->assertTrue($fresh->hasDirectPermission('articles.delete'));
    }

    public function testATeamWithoutRolesStillHasItsMembers(): void
    {
        $ops = $this->team('Ops');
        $user = User::factory()->create();

        $ops->addUser($user);

        $this->assertSame([$user->id], $ops->memberKeys());
        $this->assertSame([], $this->rolesOf($user, $ops));
    }

    public function testDeletingAUserOrATeamDeletesTheMembership(): void
    {
        $ops = $this->team('Ops', ['viewer']);
        $sales = $this->team('Sales', ['viewer']);
        [$leaving, $staying] = User::factory()->count(2)->create()->all();

        $ops->addUser($leaving);
        $sales->addUser($staying);

        $leaving->delete();
        $sales->delete();

        $this->assertSame(0, DB::table('model_has_roles')->count());
    }
}
