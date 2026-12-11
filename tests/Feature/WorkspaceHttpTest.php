<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tests\Fixtures\AppWorkspace;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Ipsocode\Acl\Workspaces\Reach;
use Ipsocode\Acl\Workspaces\RequestWorkspaceResolver;
use Ipsocode\Acl\Workspaces\UserReach;
use Mockery as m;
use RuntimeException;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class WorkspaceHttpTest extends WorkspaceTestCase
{
    protected AclWorkspace $corporate;

    protected AclWorkspace $north;

    protected AclWorkspace $branch;

    protected AclWorkspace $elsewhere;

    protected AclTeam $admins;

    protected function setUpInCoroutine(): void
    {
        $this->corporate = AclWorkspace::create(['name' => 'Corporate', 'kind' => 'corporate']);
        $this->north = AclWorkspace::create(['name' => 'North', 'kind' => 'region', 'parent_id' => $this->corporate->id]);
        $this->branch = AclWorkspace::create(['name' => 'Branch', 'kind' => 'branch', 'parent_id' => $this->north->id]);
        $this->elsewhere = AclWorkspace::create(['name' => 'Elsewhere', 'parent_id' => $this->corporate->id]);

        (new AclSeeder)->run();

        $this->admins = AclTeam::create(['name' => 'Admins']);
        $this->admins->syncTeamRoles(['manager']);

        // An org role in the root covers the whole tree.
        $admin = User::factory()->create();
        $this->admins->addUser($admin);

        $this->actingAs($admin);
    }

    public function testWorkspacesAreListedBeneathTheOneTheRequestActsIn(): void
    {
        $this->getJson('acl/workspaces')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('acl/workspaces?under=' . $this->north->id)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('acl/workspaces?kind=branch')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Branch');

        $this->withHeader('X-Workspace', (string) $this->north->id)->getJson('acl/workspaces')->assertOk()->assertJsonCount(2, 'data');
    }

    #[WithConfig('acl.models.workspace', AppWorkspace::class)]
    public function testWorkspacesAreListedBeneathOneForAnApplicationsOwnModel(): void
    {
        $this->getJson('acl/workspaces')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('acl/workspaces?under=' . $this->north->id)->assertOk()->assertJsonCount(2, 'data');
    }

    public function testAWorkspaceNameIsUniqueBeneathItsParent(): void
    {
        $sibling = AclWorkspace::create(['name' => 'Sibling', 'parent_id' => $this->corporate->id]);

        $this->postJson('acl/workspaces', ['name' => 'North', 'parent_id' => $this->corporate->id])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('acl/workspaces', ['name' => 'North', 'parent_id' => $this->north->id])->assertCreated();
        $this->putJson("acl/workspaces/{$sibling->id}", ['name' => 'North'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("acl/workspaces/{$sibling->id}", ['name' => 'Sibling', 'parent_id' => $this->corporate->id])->assertOk();
        $this->postJson('acl/workspaces', ['name' => 'Elsewhere', 'parent_id' => $this->north->id])->assertCreated();
    }

    public function testAWorkspaceIsShownWithItsAncestors(): void
    {
        $this->getJson("acl/workspaces/{$this->branch->id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Branch')
            ->assertJsonPath('data.parent_id', $this->north->id)
            ->assertJsonPath('ancestors', [$this->branch->id, $this->north->id, $this->corporate->id]);

        $this->withHeader('X-Workspace', (string) $this->north->id)->getJson("acl/workspaces/{$this->elsewhere->id}")->assertNotFound();
    }

    public function testAWorkspaceIsCreatedBeneathOneTheTeamReaches(): void
    {
        $id = $this->postJson('acl/workspaces', ['name' => 'South', 'parent_id' => $this->corporate->id])->assertCreated()->json('data.id');

        $this->getJson("acl/workspaces/{$id}")->assertOk();
        $this->withHeader('X-Workspace', (string) $this->north->id)->postJson('acl/workspaces', ['name' => 'Nowhere', 'parent_id' => $this->elsewhere->id])->assertUnprocessable();
        $this->postJson('acl/workspaces', ['name' => 'Missing', 'parent_id' => 9999])->assertUnprocessable();
        $this->postJson('acl/workspaces', [])->assertUnprocessable();
    }

    public function testAWorkspaceIsMovedButNeverBeneathItself(): void
    {
        $this->putJson("acl/workspaces/{$this->branch->id}", ['name' => 'Branch', 'parent_id' => $this->corporate->id])->assertOk();
        $this->assertSame($this->corporate->id, $this->branch->refresh()->parent_id);

        $this->putJson("acl/workspaces/{$this->corporate->id}", ['name' => 'Corporate', 'parent_id' => $this->north->id])->assertUnprocessable();
        $this->putJson("acl/workspaces/{$this->north->id}", ['name' => 'North', 'parent_id' => $this->north->id])->assertUnprocessable();
        $this->putJson("acl/workspaces/{$this->north->id}", ['name' => 'North', 'parent_id' => null])->assertUnprocessable();
    }

    public function testAWorkspaceWithChildrenCannotBeDeleted(): void
    {
        $this->deleteJson("acl/workspaces/{$this->north->id}")->assertStatus(409);
        $this->deleteJson("acl/workspaces/{$this->branch->id}")->assertNoContent();
        $this->deleteJson("acl/workspaces/{$this->north->id}")->assertNoContent();
    }

    public function testAUserIsGivenAndLosesAnOrgRoleInAWorkspace(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();

        $this->postJson("acl/teams/{$ops->id}/users", ['user_id' => $user->id, 'workspace' => $this->north->id])->assertCreated();
        $this->assertSame(1, $this->orgRoles($user)->count());

        // The workspace chain rule is a validation error.
        $this->postJson("acl/teams/{$ops->id}/users", ['user_id' => $user->id, 'workspace' => $this->branch->id])->assertUnprocessable();

        $this->deleteJson("acl/teams/{$ops->id}/users/{$user->id}?workspace={$this->north->id}")->assertNoContent();
        $this->assertSame(0, $this->orgRoles($user)->count());
    }

    public function testTheReachListsEveryWorkspaceTheOrgRolesCoverInTreeOrder(): void
    {
        $response = $this->getJson('acl/reach')->assertOk()
            ->assertJsonCount(4, 'data.workspaces')
            ->assertJsonMissingPath('data.tenants')
            ->assertJsonPath('data.switch', ['tenant' => false, 'workspace' => true])
            ->assertJsonPath('data.current.workspace', $this->corporate->id)
            ->assertJsonPath('data.current.team', $this->admins->id)
            ->assertJsonPath('data.org_roles.0.team.name', 'Admins')
            ->assertJsonPath('data.org_roles.0.workspace.name', 'Corporate');

        $this->assertSame(
            ['Corporate', 'North', 'Branch', 'Elsewhere'],
            array_column($response->json('data.workspaces'), 'name'),
        );
        $this->assertSame([0, 1, 2, 1], array_column($response->json('data.workspaces'), 'depth'));
        $this->assertSame([$this->corporate->id], array_unique(array_column($response->json('data.workspaces'), 'org_role_workspace_id')));
        $this->assertSame([null, $this->corporate->id, $this->north->id, $this->corporate->id], array_column($response->json('data.workspaces'), 'parent_id'));
    }

    public function testTheCurrentWorkspaceFollowsTheRequest(): void
    {
        $this->withHeader('X-Workspace', (string) $this->north->id)->getJson('acl/reach')->assertOk()
            ->assertJsonPath('data.current.workspace', $this->north->id)
            ->assertJsonCount(4, 'data.workspaces');
    }

    public function testAUserWithOneOrgRoleInALeafHasNothingToSwitchBetween(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['manager']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);

        $this->actingAs($user)->getJson('acl/reach')->assertOk()
            ->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.workspaces.0.id', $this->branch->id)
            ->assertJsonPath('data.switch.workspace', false);
    }

    public function testTheOrgRoleThatCoversAWorkspaceIsNamedForEachOne(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $ops->syncTeamRoles(['manager']);
        $sales->syncTeamRoles(['manager']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);
        $sales->addUser($user, $this->elsewhere->id);

        $response = $this->actingAs($user)->withHeader('X-Workspace', (string) $this->branch->id)->getJson('acl/reach')->assertOk();

        $this->assertSame(
            [$this->branch->id => $this->branch->id, $this->elsewhere->id => $this->elsewhere->id],
            array_column($response->json('data.workspaces'), 'org_role_workspace_id', 'id'),
        );
        $this->assertCount(2, $response->json('data.org_roles'));
    }

    public function testTheReachOfAUserWithNoOrgRoleIsEmpty(): void
    {
        $reach = $this->app->make(UserReach::class)->for(User::factory()->create());

        $this->assertSame([], $reach['org_roles']);
        $this->assertSame([], $reach['workspaces']);
        $this->assertNull($reach['current']['team']);
        $this->assertSame(['tenant' => false, 'workspace' => false], $reach['switch']);
    }

    public function testTheReachAsksTheSameNumberOfQueriesForFewAndManyWorkspaces(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('acl/reach')->assertOk();

            return count(DB::getQueryLog());
        };

        $count();
        $few = $count();

        foreach (range(1, 40) as $number) {
            AclWorkspace::create(['name' => 'Extra ' . $number, 'parent_id' => $this->north->id]);
        }

        $count();
        $this->assertSame($few, $count());
    }

    public function testAnOrgRoleBelowHomeActsInItsWorkspace(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['manager']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->north->id);

        $this->actingAs($user)->getJson('acl/workspaces')->assertOk()->assertJsonCount(2, 'data');
    }

    public function testAUserIsAddedInTheWorkspaceTheRequestActsInUnlessTheCallerCannotReachIt(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();

        $this->withHeader('X-Workspace', (string) $this->north->id)->postJson("acl/teams/{$ops->id}/users", ['user_id' => $user->id])->assertCreated();
        $this->assertSame($this->north->id, $this->orgRoles($user)->value('model_has_roles.team_id'));

        $other = User::factory()->create();
        $this->withHeader('X-Workspace', (string) $this->north->id)->postJson("acl/teams/{$ops->id}/users", ['user_id' => $other->id, 'workspace' => $this->elsewhere->id])->assertUnprocessable();
        $this->withHeader('X-Workspace', (string) $this->north->id)->postJson("acl/teams/{$ops->id}/users", ['user_id' => $other->id, 'workspace' => 0])->assertUnprocessable();
        $this->postJson("acl/teams/{$ops->id}/users", ['user_id' => $other->id, 'workspace' => 9999])->assertUnprocessable();
        $this->assertSame(0, $this->orgRoles($other)->count());
    }

    public function testTheTreeHasOneRootThatCannotBeMovedOrDeleted(): void
    {
        $this->postJson('acl/workspaces', ['name' => 'Root'])->assertUnprocessable();
        $this->postJson('acl/workspaces', ['name' => 'Root', 'parent_id' => null])->assertUnprocessable();
        $this->putJson("acl/workspaces/{$this->branch->id}", ['name' => 'Branch', 'parent_id' => null])->assertUnprocessable();
        $this->putJson("acl/workspaces/{$this->corporate->id}", ['name' => 'Group', 'parent_id' => $this->branch->id])->assertUnprocessable();
        $this->deleteJson("acl/workspaces/{$this->corporate->id}")->assertUnprocessable();

        // The root is renamed, and stays the root.
        $this->putJson("acl/workspaces/{$this->corporate->id}", ['name' => 'Group', 'parent_id' => null])->assertOk();
        $this->assertSame($this->corporate->id, Workspaces::scoped()->whereIsRoot()->value('id'));
        $this->assertSame($this->corporate->id, Workspaces::root()->getKey());
    }

    public function testAWorkspaceThatDoesNotExistIsRefusedAndNotRemembered(): void
    {
        $this->withHeader('X-Workspace', '987654')->getJson('acl/teams')->assertForbidden();
        $reach = $this->app->make(Reach::class);

        $this->assertFalse($reach->exists(987654));
        $this->assertSame([], $reach->ancestorsOf(987654));
        $this->assertSame([$this->north->id, $this->corporate->id], $reach->ancestorsOf($this->north->id));
    }

    public function testADeleteThatFailsKeepsTheWorkspacesAssignmentsAndRoles(): void
    {
        $user = User::factory()->create();
        $this->admins->addUser($user, $this->north->id);

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId($this->north->id);
        Role::create(['name' => 'local', 'team_id' => $this->north->id]);
        $assignments = DB::table(Config::modelHasRolesTable())->where('team_id', $this->north->id)->count();
        $this->assertGreaterThan(0, $assignments);

        $failure = new RuntimeException('The delete was refused.');
        AclWorkspace::deleting(static fn () => throw $failure);

        try {
            $this->north->delete();
            $this->fail('The delete should have failed.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($failure, $thrown);
            $this->assertSame($assignments, DB::table(Config::modelHasRolesTable())->where('team_id', $this->north->id)->count());
            $this->assertTrue(Role::query()->where('name', 'local')->exists());
        }
    }

    public function testAMemberOfTwoWorkspacesIsListedOncePerOrgRoleWithinTheReach(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);
        $ops->addUser($user, $this->elsewhere->id);

        $this->getJson("acl/teams/{$ops->id}/users")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user', $user->id);

        $this->withHeader('X-Workspace', (string) $this->north->id)->getJson("acl/teams/{$ops->id}/users")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.workspace.id', $this->branch->id);
    }

    public function testAMemberIsMovedAndTheEntryInTheTargetIsReturned(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);

        $this->patchJson("acl/teams/{$ops->id}/users/{$user->id}", ['from' => $this->branch->id, 'to' => $this->elsewhere->id])->assertOk()
            ->assertJsonPath('data', ['user' => $user->id, 'workspace' => ['id' => $this->elsewhere->id, 'name' => 'Elsewhere', 'kind' => null]]);

        $this->assertSame([$this->elsewhere->id], $this->orgRoles($user)->pluck('model_has_roles.team_id')->all());
    }

    public function testAMoveIsRefusedForAnOrgRoleTheUserDoesNotHoldAWorkspaceOutsideTheReachOrAClash(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);
        $sales->addUser($user, $this->elsewhere->id);
        $url = "acl/teams/{$ops->id}/users/{$user->id}";

        $this->patchJson($url, ['from' => $this->north->id, 'to' => $this->elsewhere->id])->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->patchJson($url, ['from' => $this->branch->id, 'to' => 9999])->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->patchJson($url, ['from' => $this->branch->id, 'to' => $this->elsewhere->id])->assertStatus(409);
        $this->patchJson($url, ['from' => $this->branch->id])->assertUnprocessable();

        $this->assertSame(2, $this->orgRoles($user)->count());

        $nobody = User::factory()->create();
        $this->actingAs($nobody)->patchJson($url, ['from' => $this->branch->id, 'to' => $this->north->id])->assertForbidden();
    }

    public function testAnOrgRoleBelowHomeRemovesAndListsOnlyWithinItsReach(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $south = AclWorkspace::create(['name' => 'South', 'parent_id' => $this->corporate->id]);
        $inNorth = User::factory()->create();
        $inSouth = User::factory()->create();
        $ops->addUser($inNorth, $this->branch->id);
        $ops->addUser($inSouth, $south->id);

        $this->admins->addUser($user = User::factory()->create(), $this->north->id);
        $this->admins->syncTeamRoles(['manager']);

        $this->getJson("acl/teams/{$ops->id}/users")->assertOk()->assertJsonCount(2, 'data');

        // The header stays on the test's requests from here on.
        $north = $this->withHeader('X-Workspace', (string) $this->north->id);

        $north->getJson("acl/teams/{$ops->id}/users")->assertOk()->assertJsonPath('data', [['user' => $inNorth->id, 'workspace' => ['id' => $this->branch->id, 'name' => 'Branch', 'kind' => 'branch']]]);

        $north->deleteJson("acl/teams/{$ops->id}/users/{$inSouth->id}?workspace={$south->id}")->assertUnprocessable();
        $north->deleteJson("acl/teams/{$ops->id}/users/{$inSouth->id}")->assertNoContent();
        $this->assertSame(1, $this->orgRoles($inSouth)->count());

        $north->deleteJson("acl/teams/{$ops->id}/users/{$inNorth->id}")->assertNoContent();
        $this->assertSame(0, $this->orgRoles($inNorth)->count());
    }

    public function testRemovingAMemberBelowHomeReleasesEachOrgRoleInTheReach(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['manager']);
        $south = AclWorkspace::create(['name' => 'South', 'parent_id' => $this->north->id]);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);
        $ops->addUser($user, $south->id);

        DB::enableQueryLog();

        $this->withHeader('X-Workspace', (string) $this->north->id)->deleteJson("acl/teams/{$ops->id}/users/{$user->id}")->assertNoContent();

        $deletes = array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with($query['query'], 'delete from') && str_contains($query['query'], Config::modelHasRolesTable()));

        $this->assertCount(2, $deletes);
        $this->assertSame(0, $this->orgRoles($user)->count());
    }

    public function testAFailedReleaseLeavesTheOrgRolesInPlace(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $south = AclWorkspace::create(['name' => 'South', 'parent_id' => $this->north->id]);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);
        $ops->addUser($user, $south->id);

        $failure = new RuntimeException('The connection was lost.');
        $real = $this->app->make(OrgRoles::class);
        $calls = 0;

        $orgs = m::mock(OrgRoles::class, [$this->app->make(PermissionRegistrar::class), $this->app->make(Reach::class)])->makePartial();
        $orgs->shouldReceive('remove')->andReturnUsing(function (Model $user, array $roles, int|string $workspace) use ($real, $failure, &$calls): void {
            if (++$calls === 2) {
                throw $failure;
            }

            $real->remove($user, $roles, $workspace);
        });
        $this->app->instance(OrgRoles::class, $orgs);

        try {
            $ops->removeUser($user);
            $this->fail('The release should have failed.');
        } catch (RuntimeException $thrown) {
            $this->assertSame($failure, $thrown);
        }

        $this->assertSame(2, $this->orgRoles($user)->count());
    }

    public function testAWorkspaceKeyMustBeOneKey(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();

        $this->postJson("acl/teams/{$ops->id}/users", ['user_id' => $user->id, 'workspace' => [1]])->assertUnprocessable();
        $this->postJson('acl/workspaces', ['name' => 'Odd', 'parent_id' => [$this->north->id]])->assertUnprocessable();
    }

    public function testAMoveThatRelatesTwoOrgRolesIsRefused(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $sales = AclTeam::create(['name' => 'Sales']);
        $ops->syncTeamRoles(['manager']);
        $sales->syncTeamRoles(['manager']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->branch->id);
        $sales->addUser($user, $this->elsewhere->id);

        // Elsewhere would end up above Branch, where the user holds another org role.
        $this->putJson("acl/workspaces/{$this->branch->id}", ['name' => 'Branch', 'parent_id' => $this->elsewhere->id])->assertUnprocessable();
        $this->assertSame($this->north->id, $this->branch->refresh()->parent_id);

        $sales->removeUser($user);
        $this->putJson("acl/workspaces/{$this->branch->id}", ['name' => 'Branch', 'parent_id' => $this->elsewhere->id])->assertOk();
    }

    public function testTheHomeWorkspaceRemovesEveryOrgRoleOfATeamWhenNoneIsNamed(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->north->id);

        $this->deleteJson("acl/teams/{$ops->id}/users/{$user->id}")->assertNoContent();
        $this->assertSame(0, $this->orgRoles($user)->count());
    }

    public function testAnEmptyWorkspaceHeaderForgetsTheSelection(): void
    {
        $resolver = $this->app->make(RequestWorkspaceResolver::class);
        $session = $this->app->make('session')->driver();

        $request = fn (?string $header): Request => tap(Request::create('/'), function (Request $request) use ($session, $header): void {
            $request->setHypervelSession($session);
            $header === null || $request->headers->set('X-Workspace', $header);
        });

        $this->assertSame('5', $resolver->resolve($request('5')));
        $this->assertSame('5', $resolver->resolve($request(null)));
        $this->assertNull($resolver->resolve($request('')));
        $this->assertNull($resolver->resolve($request(null)));
    }
}
