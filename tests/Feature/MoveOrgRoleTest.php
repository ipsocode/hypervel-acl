<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Exceptions\UserNotInTeam;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class MoveOrgRoleTest extends WorkspaceTestCase
{
    protected AclWorkspace $north;

    protected AclWorkspace $south;

    protected function setUpInCoroutine(): void
    {
        $corporate = AclWorkspace::create(['name' => 'Corporate']);
        $this->north = AclWorkspace::create(['name' => 'North', 'parent_id' => $corporate->getKey()]);
        $this->south = AclWorkspace::create(['name' => 'South', 'parent_id' => $corporate->getKey()]);

        (new AclSeeder)->run();
    }

    public function testMovingAUserLeavesOneAssignmentUnderTheTarget(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['viewer']);
        $user = User::factory()->create();
        $north = $this->north;
        $south = $this->south;

        $ops->addUser($user, $north->getKey());
        $ops->moveUser($user, $north->getKey(), $south->getKey());

        $rows = DB::table('model_has_roles')->get();

        $this->assertCount(1, $rows);
        $this->assertEquals($south->getKey(), $rows[0]->team_id);
    }

    public function testMovingAUserWhoDoesNotHoldTheTeamThereFails(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $north = $this->north;
        $south = $this->south;

        $this->expectException(UserNotInTeam::class);

        $ops->moveUser($user, $north->getKey(), $south->getKey());
    }

    public function testAMoveIntoAWorkspaceThatReferencesAnotherOrgRoleIsRefusedAndKeepsTheOldOne(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $user = User::factory()->create();
        $north = $this->north;
        $south = $this->south;

        $ops->addUser($user, $north->getKey());
        $sales->addUser($user, $south->getKey());

        try {
            $ops->moveUser($user, $north->getKey(), $south->getKey());
            $this->fail('The move should have been refused.');
        } catch (UserAlreadyInTeam) {
            $this->assertSame(2, DB::table('model_has_roles')->count());
            $this->assertSame([$user->id], $ops->memberKeys());
        }
    }

    public function testMovingAWorkspaceMovesEveryOrgRoleHeldInIt(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        $north = $this->north;
        $south = $this->south;

        $ops->addUser($a, $north->getKey());
        $sales->addUser($b, $north->getKey());
        $ops->addUser($c, $south->getKey());

        $this->assertSame(2, Teams::moveWorkspace($north->getKey(), $south->getKey()));

        $this->assertSame(0, DB::table('model_has_roles')->where('team_id', $north->getKey())->count());
        $this->assertSame(3, DB::table('model_has_roles')->where('team_id', $south->getKey())->count());
    }

    public function testAUserWhoAlreadyHoldsTheTeamInTheTargetKeepsOneAssignment(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $north = $this->north;
        $south = $this->south;

        $ops->addUser($user, $north->getKey());
        DB::table('model_has_roles')->insert([
            'role_id' => DB::table('model_has_roles')->value('role_id'),
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
            'team_id' => $south->getKey(),
        ]);

        Teams::moveWorkspace($north->getKey(), $south->getKey());

        $this->assertSame(1, DB::table('model_has_roles')->count());
    }

    public function testMovingAWorkspaceIsRefusedWhenAMovedUserHoldsAnotherTeamInTheTarget(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $user = User::factory()->create();

        $ops->addUser($user, $this->north->getKey());
        $sales->addUser($user, $this->south->getKey());

        try {
            Teams::moveWorkspace($this->north->getKey(), $this->south->getKey());
            $this->fail('The move should have been refused.');
        } catch (UserAlreadyInTeam) {
            $this->assertSame(1, DB::table('model_has_roles')->where('team_id', $this->north->getKey())->count());
            $this->assertSame(1, DB::table('model_has_roles')->where('team_id', $this->south->getKey())->count());
        }
    }

    public function testMovingAWorkspaceIsRefusedWhenAMovedUserHoldsAnotherTeamBeneathTheTarget(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $user = User::factory()->create();
        $store = AclWorkspace::create(['name' => 'Store', 'parent_id' => $this->south->getKey()]);

        $ops->addUser($user, $this->north->getKey());
        $sales->addUser($user, $store->getKey());

        try {
            Teams::moveWorkspace($this->north->getKey(), $this->south->getKey());
            $this->fail('The move should have been refused.');
        } catch (UserAlreadyInTeam) {
            $this->assertSame(1, DB::table('model_has_roles')->where('team_id', $this->north->getKey())->count());
            $this->assertSame(1, DB::table('model_has_roles')->where('team_id', $store->getKey())->count());
        }
    }

    public function testMovingAnEmptyWorkspaceMovesNothing(): void
    {
        $north = $this->north;
        $south = $this->south;

        $this->assertSame(0, Teams::moveWorkspace($north->getKey(), $south->getKey()));
    }

    public function testAMoveLeavesAnotherUsersCachedAssignmentsAndTheTokenAlone(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['viewer']);
        [$mover, $bystander] = User::factory()->count(2)->create()->all();
        $ops->addUser($mover, $this->north->getKey());
        $ops->addUser($bystander, $this->north->getKey());

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->north->getKey());
        $this->assertTrue(User::find($bystander->id)->can('articles.view'));
        $this->assertTrue(User::find($mover->id)->can('articles.view'));

        $store = $registrar->getCacheStore();
        $token = $store->get('hypervel.permission.cache.model.token');
        $catalog = $store->get($registrar->getCacheKey());

        $ops->moveUser($mover, $this->north->getKey(), $this->south->getKey());

        $this->assertSame($token, $store->get('hypervel.permission.cache.model.token'));
        $this->assertSame($catalog, $store->get($registrar->getCacheKey()));

        $registrar->setPermissionsTeamId($this->north->getKey());
        DB::enableQueryLog();
        $this->assertTrue(User::find($bystander->id)->can('articles.view'));
        $this->assertSame([], array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'model_has_roles'))));
        DB::disableQueryLog();

        // The mover's very next check passes in the target and fails in the source.
        $registrar->setPermissionsTeamId($this->south->getKey());
        $this->assertTrue(User::find($mover->id)->can('articles.view'));
        $registrar->setPermissionsTeamId($this->north->getKey());
        $this->assertFalse(User::find($mover->id)->can('articles.view'));
    }

    public function testMovingAWorkspaceChecksRightInBothAndKeepsTheToken(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['viewer']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->north->getKey());

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->north->getKey());
        $this->assertTrue(User::find($user->id)->can('articles.view'));
        $token = $registrar->getCacheStore()->get('hypervel.permission.cache.model.token');

        Teams::moveWorkspace($this->north->getKey(), $this->south->getKey());

        $this->assertSame($token, $registrar->getCacheStore()->get('hypervel.permission.cache.model.token'));
        $registrar->setPermissionsTeamId($this->north->getKey());
        $this->assertFalse(User::find($user->id)->can('articles.view'));
        $registrar->setPermissionsTeamId($this->south->getKey());
        $this->assertTrue(User::find($user->id)->can('articles.view'));
    }

    public function testMovingAWorkspaceWritesTheSameNumberOfQueriesForFewAndManyOrgRoles(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $users = User::factory()->count(30)->create();

        foreach ($users->take(5) as $user) {
            $ops->addUser($user, $this->north->getKey());
        }

        $writes = fn (): int => count(array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^(update|delete|insert)/i', $query['query']) === 1));

        DB::enableQueryLog();
        Teams::moveWorkspace($this->north->getKey(), $this->south->getKey());
        $few = $writes();
        DB::flushQueryLog();

        foreach ($users as $user) {
            $ops->addUser($user, $this->north->getKey());
        }

        DB::flushQueryLog();
        Teams::moveWorkspace($this->north->getKey(), $this->south->getKey());

        $this->assertSame($few, $writes());
    }
}
