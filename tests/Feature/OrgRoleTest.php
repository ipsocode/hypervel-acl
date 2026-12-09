<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class OrgRoleTest extends TestCase
{
    protected function setUpInCoroutine(): void
    {
        (new AclSeeder)->run();
    }

    public function testAddingAUserWritesOneRowWithTheWorkspaceAsItsTeamKeyAndRemovingDeletesIt(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();

        $ops->addUser($user);

        $rows = DB::table('model_has_roles')->get();

        $this->assertCount(1, $rows);
        $this->assertSame(Workspace::HOME, $rows[0]->team_id);
        $this->assertSame($user->id, $rows[0]->model_id);
        $this->assertSame(Teams::roleName($ops), $this->orgRoles($user)->value('roles.name'));

        $ops->removeUser($user);

        $this->assertSame(0, DB::table('model_has_roles')->count());
    }

    public function testAnEmptyTeamStillHoldsItsMembers(): void
    {
        $team = AclTeam::create(['name' => 'Empty']);
        $user = User::factory()->create();

        $team->addUser($user);

        $this->assertSame([$user->id], $team->memberKeys());

        $team->removeUser($user);
        $this->assertSame([], $team->memberKeys());
    }

    public function testAddingOneUserLeavesAnotherUsersCachedAssignmentsAlone(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['viewer']);
        [$member, $newcomer] = User::factory()->count(2)->create()->all();
        $ops->addUser($member);

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(Workspace::HOME);
        $this->assertTrue(User::find($member->id)->can('articles.view'));

        $ops->addUser($newcomer);
        $registrar->setPermissionsTeamId(Workspace::HOME);

        DB::enableQueryLog();
        $this->assertTrue(User::find($member->id)->can('articles.view'));

        $permissionQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'model_has_roles') || str_contains($query['query'], 'role_has_permissions') || str_contains($query['query'], '"permissions"'));

        $this->assertSame([], array_values($permissionQueries));
    }

    public function testACheckOutsideARequestSeesAChangeToTheTeamAtOnce(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['viewer']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $ops->syncTeamRoles(['editor']);

        // No request has run since the change, as in a queued job.
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        $this->assertTrue(User::find($user->id)->can('articles.edit'));
        $this->assertFalse(User::find($user->id)->can('articles.view'));
    }
}
