<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Request;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Http\Middleware\ResolveAcl;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;
use Symfony\Component\HttpFoundation\Response;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class FlatWorkspaceTest extends WorkspaceTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->get('config')->set('acl.models.workspace', null);
    }

    public function testFlatWorkspacesAreKeysTheApplicationIdentifies(): void
    {
        $reach = $this->app->make(Reach::class);

        $this->assertSame(['berlin'], $reach->ancestorsOf('berlin'));
        $this->assertSame(['berlin'], $reach->beneath('berlin'));
    }

    public function testAnOrgRoleCoversOnlyItsOwnWorkspace(): void
    {
        $reach = $this->app->make(Reach::class);

        $this->assertTrue($reach->covers('berlin', 'berlin'));
        $this->assertFalse($reach->covers('berlin', 'paris'));
        $this->assertTrue($reach->covers(Workspace::HOME, 'paris'));
    }

    public function testFlatWorkspacesAreSiblingsOfEachOther(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $user = User::factory()->create();

        $ops->addUser($user, 'berlin');
        $sales->addUser($user, 'paris');

        $this->assertSame(2, $this->orgRoles($user)->count());

        $this->expectException(UserAlreadyInTeam::class);

        $sales->addUser($user, 'berlin');
    }

    public function testTheOrgRolesBeneathAFlatWorkspaceAreThoseHeldInIt(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $orgs = $this->app->make(OrgRoles::class);

        $ops->addUser(User::factory()->create(), 'berlin');
        $ops->addUser(User::factory()->create(), 'paris');

        $berlin = $this->app->make(Reach::class)->whereBeneath($orgs->forTeam($ops), $orgs->workspaceColumn(), 'berlin');

        $this->assertSame(1, $berlin->count());
        $this->assertSame(2, $this->app->make(Reach::class)->whereBeneath($orgs->forTeam($ops), $orgs->workspaceColumn(), Workspace::HOME)->count());
        $this->assertTrue($this->app->make(Reach::class)->exists('berlin'));
    }

    public function testRolesApplyInTheWorkspaceTheRequestNames(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();

        (new AclSeeder)->run();

        $ops->syncTeamRoles(['editor']);
        $ops->addUser($user);

        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $request->setHypervelSession($this->app->make('session')->driver());
        $request->headers->set('X-Workspace', 'berlin');

        $this->app->make(ResolveAcl::class)->handle($request, fn () => new Response);

        // The org role is held at home, which covers berlin: the request acts in berlin with the home org role.
        $this->assertSame('berlin', Workspace::id());
        $this->assertSame(Workspace::HOME, getPermissionsTeamId());
        $this->assertTrue(User::find($user->id)->can('articles.edit'));
        $this->assertSame(1, $this->orgRoles($user)->where('model_has_roles.team_id', Workspace::HOME)->count());
    }

    public function testTheReachOfFlatWorkspacesIsTheKeysOfTheOrgRoles(): void
    {
        (new AclSeeder)->run();

        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['manager']);
        $user = User::factory()->create();
        $ops->addUser($user, 'berlin');

        $this->actingAs($user)->withHeader('X-Workspace', 'berlin')->getJson('acl/reach')->assertOk()
            ->assertJsonPath('data.workspaces', [['id' => 'berlin', 'name' => null, 'kind' => null, 'parent_id' => null, 'depth' => 0, 'org_role_workspace_id' => 'berlin']])
            ->assertJsonPath('data.current.workspace', 'berlin')
            ->assertJsonPath('data.switch.workspace', false);
    }

    public function testOnlyTheReachRouteExists(): void
    {
        $this->assertFalse($this->app->make('router')->has('acl.workspaces.index'));
    }
}
