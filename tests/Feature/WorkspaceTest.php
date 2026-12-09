<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Http\Request;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Http\Middleware\ResolveAcl;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Models\Role;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;
use Ipsocode\Acl\Workspaces\RequestWorkspaceResolver;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

use function Hypervel\Coroutine\parallel;

class WorkspaceTest extends WorkspaceTestCase
{
    protected AclWorkspace $corporate;

    protected AclWorkspace $north;

    protected AclWorkspace $branchA;

    protected AclWorkspace $branchB;

    protected AclWorkspace $south;

    protected function setUpInCoroutine(): void
    {
        $this->corporate = AclWorkspace::create(['name' => 'Corporate']);
        $this->north = AclWorkspace::create(['name' => 'North', 'parent_id' => $this->corporate->id]);
        $this->branchA = AclWorkspace::create(['name' => 'Branch A', 'parent_id' => $this->north->id]);
        $this->branchB = AclWorkspace::create(['name' => 'Branch B', 'parent_id' => $this->north->id]);
        $this->south = AclWorkspace::create(['name' => 'South', 'parent_id' => $this->corporate->id]);

        (new AclSeeder)->run();
    }

    /**
     * Run a request as the user in a workspace, and return the response status.
     */
    protected function requestIn(User $user, int|string|null $workspace): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $request->setHypervelSession($this->app->make('session')->driver());

        if ($workspace !== null) {
            $request->headers->set('X-Workspace', (string) $workspace);
        }

        $this->app->make(ResolveAcl::class)->handle($request, fn (): Response => new Response);
    }

    /**
     * Count the role rows a user holds in the given workspaces.
     */
    protected function rows(User $user, AclWorkspace|int ...$workspaces): int
    {
        return $this->orgRoles($user)
            ->whereIn('model_has_roles.team_id', array_map(fn (AclWorkspace|int $workspace) => $workspace instanceof AclWorkspace ? $workspace->id : $workspace, $workspaces))
            ->count();
    }

    /**
     * Check a permission as the user acting in a workspace, with the org role that covers it.
     */
    protected function canIn(User $user, AclWorkspace|int $workspace, string $permission): bool
    {
        $key = $workspace instanceof AclWorkspace ? $workspace->id : $workspace;
        $reach = $this->app->make(Reach::class);
        $held = $this->orgRoles($user)->pluck('model_has_roles.team_id')->first(fn (int|string $held): bool => $reach->covers($held, $key));

        return Workspace::run($key, function () use ($user, $held, $key, $permission): bool {
            $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId($held ?? $key);

            return User::find($user->id)->can($permission);
        });
    }

    /**
     * Create the Ops team with the editor role, and a member holding it in North.
     *
     * @return array{AclTeam, User}
     */
    protected function ops(): array
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);

        $user = User::factory()->create();
        $ops->addUser($user, $this->north->id);

        return [$ops, $user];
    }

    public function testWorkspacesAreIsolatedBetweenCoroutines(): void
    {
        [$north, $south] = parallel([
            function (): int|string {
                Workspace::set($this->north->id);
                usleep(5000);

                return Workspace::id();
            },
            function (): int|string {
                Workspace::set($this->south->id);
                usleep(5000);

                return Workspace::id();
            },
        ]);

        $this->assertSame($this->north->id, $north);
        $this->assertSame($this->south->id, $south);

        Workspace::set('');
        $this->assertSame($this->corporate->id, Workspace::id());
    }

    public function testTheSeederCreatesTheRolesOnceWhateverTheNumberOfWorkspaces(): void
    {
        $this->assertSame(1, DB::table('roles')->where('name', 'editor')->count());
        $this->assertSame(0, DB::table('roles')->where('name', 'editor')->whereNotNull('team_id')->count());
    }

    public function testOnlyTheTenantHasItsOwnCacheKey(): void
    {
        $registrar = $this->app->make(PermissionRegistrar::class);

        $home = $registrar->getCacheKey();
        $north = Workspace::run($this->north->id, fn () => $registrar->getCacheKey());
        $tenant = Tenant::run('acme', fn () => Workspace::run($this->north->id, fn () => $registrar->getCacheKey()));

        // A workspace is the framework's team, not a partition: it has no cache of its own.
        $this->assertSame($home, $north);
        $this->assertNotSame($home, $tenant);
        $this->assertStringContainsString(':tenant:', $tenant);
    }

    public function testTheTreeAnswersAncestorsAndDescendants(): void
    {
        $reach = $this->app->make(Reach::class);

        $this->assertSame([$this->branchA->id, $this->north->id, $this->corporate->id], $reach->ancestorsOf($this->branchA->id));
        $this->assertEqualsCanonicalizing([$this->corporate->id, $this->north->id, $this->branchA->id, $this->branchB->id, $this->south->id], $reach->beneath($this->corporate->id));
        $this->assertSame($this->north->id, $this->branchA->parent->id);
        $this->assertSame(2, $this->north->children()->count());
        $this->assertEqualsCanonicalizing([$this->north->id, $this->branchA->id, $this->branchB->id], AclWorkspace::under($this->north->id)->pluck('id')->all());
    }

    public function testTheCoveringOrgRoleIsFoundWithOneQueryAndNoCacheRead(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->north->id);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->requestIn($user, $this->branchA->id);

        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "cache"')));
        $this->assertCount(1, array_filter($queries, fn (string $sql): bool => str_contains($sql, 'model_has_roles')));
        $this->assertSame($this->north->id, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());
    }

    public function testAnOrgRoleAppliesInItsWorkspaceAndBeneath(): void
    {
        $reach = $this->app->make(Reach::class);

        $this->assertEqualsCanonicalizing([$this->north->id, $this->branchA->id, $this->branchB->id], $reach->beneath($this->north->id));
        $this->assertCount(5, $reach->beneath($this->corporate->id));
        $this->assertTrue($reach->covers($this->north->id, $this->branchA->id));
        $this->assertTrue($reach->covers($this->north->id, $this->north->id));
        $this->assertTrue($reach->covers($this->corporate->id, $this->south->id));
        $this->assertFalse($reach->covers($this->north->id, $this->south->id));
        $this->assertFalse($reach->covers($this->branchA->id, $this->north->id));
    }

    public function testAnOrgRoleAppliesInItsReachWithoutAnyWrite(): void
    {
        [, $user] = $this->ops();

        // One assignment, in North: Branch A is beneath it and needs no row.
        $this->assertSame(1, $this->rows($user, $this->north));
        $this->assertTrue($this->canIn($user, $this->north, 'articles.edit'));
        $this->assertTrue($this->canIn($user, $this->branchA, 'articles.edit'));
        $this->assertFalse($this->canIn($user, $this->south, 'articles.edit'));

        $this->requestIn($user, $this->branchA->id);

        $this->assertSame(0, $this->rows($user, $this->branchA));
        $this->assertSame(1, $this->orgRoles($user)->count());
    }

    public function testAnUnrelatedOrgRoleGivesNoPermissionsInAnotherWorkspace(): void
    {
        [, $user] = $this->ops();
        $sales = AclTeam::create(['name' => 'Sales']);
        $sales->syncTeamRoles(['viewer']);
        $sales->addUser($user, $this->south->id);

        $this->assertTrue($this->canIn($user, $this->branchA, 'articles.edit'));
        $this->assertFalse($this->canIn($user, $this->branchA, 'articles.view'));
        $this->assertTrue($this->canIn($user, $this->south, 'articles.view'));
        $this->assertFalse($this->canIn($user, $this->south, 'articles.edit'));
    }

    public function testATeamChangeWritesNoRowAndReachesEveryWorkspaceAtOnce(): void
    {
        [$ops, $user] = $this->ops();

        $before = DB::table('model_has_roles')->get()->all();

        $ops->syncTeamRoles(['viewer']);

        $this->assertEquals($before, DB::table('model_has_roles')->get()->all());
        $this->assertTrue($this->canIn($user, $this->north, 'articles.view'));
        $this->assertTrue($this->canIn($user, $this->branchA, 'articles.view'));
        $this->assertFalse($this->canIn($user, $this->branchA, 'articles.edit'));
    }

    public function testAWorkspaceNoOrgRoleCoversIsRefused(): void
    {
        [, $user] = $this->ops();

        $this->expectExceptionMessage('No org role of the user covers the workspace.');

        $this->requestIn($user, $this->south->id);
    }

    public function testAUserWithNoOrgRoleIsRefused(): void
    {
        $this->expectExceptionMessage('The user holds no org role.');

        $this->requestIn(User::factory()->create(), null);
    }

    public function testTheOnlyOrgRolesWorkspaceIsTheDefault(): void
    {
        [, $user] = $this->ops();

        $this->requestIn($user, null);

        $this->assertEquals($this->north->id, Workspace::id());
    }

    public function testARootOrgRoleCoversEveryWorkspaceAndIsTheDefault(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $this->requestIn($user, null);
        $this->assertEquals($this->corporate->id, Workspace::id());

        $this->requestIn($user, $this->branchB->id);
        $this->assertEquals($this->branchB->id, Workspace::id());
    }

    public function testSeveralOrgRolesNeedAWorkspaceToChooseBetween(): void
    {
        [$ops, $user] = $this->ops();
        $sales = AclTeam::create(['name' => 'Sales']);
        $sales->addUser($user, $this->south->id);

        // The permissions team is the workspace the covering org role is held in.
        $this->requestIn($user, $this->south->id);
        $this->assertEquals($this->south->id, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());

        $this->requestIn($user, $this->branchA->id);
        $this->assertEquals($this->north->id, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());

        // Neither org role covers the root.
        $this->expectExceptionMessage('No org role of the user covers the workspace.');
        $this->requestIn($user, $this->corporate->id);
    }

    public function testTheSelectedWorkspaceIsKeptInTheSession(): void
    {
        [$ops, $user] = $this->ops();

        $this->requestIn($user, $this->branchA->id);
        $this->assertEquals($this->branchA->id, session(RequestWorkspaceResolver::SESSION_KEY));

        // A later request naming none acts in the selection.
        Workspace::set(null);
        $this->requestIn($user, null);
        $this->assertEquals($this->branchA->id, Workspace::id());

        // A selection the user's org roles no longer cover is refused once, then forgotten.
        $ops->removeUser($user);
        $sales = AclTeam::create(['name' => 'Sales']);
        $sales->addUser($user, $this->south->id);

        try {
            $this->requestIn($user, null);
            $this->fail('The workspace should have been refused.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertNull(session(RequestWorkspaceResolver::SESSION_KEY));
        $this->requestIn($user, null);
        $this->assertEquals($this->south->id, Workspace::id());
    }

    public function testOrgRolesInWorkspacesThatReferenceEachOtherAreRefused(): void
    {
        [, $user] = $this->ops();
        $sales = AclTeam::create(['name' => 'Sales']);

        foreach ([$this->north, $this->branchA, $this->corporate, Workspace::HOME] as $workspace) {
            try {
                $sales->addUser($user, $workspace instanceof AclWorkspace ? $workspace->id : $workspace);
                $this->fail('The org role should have been refused.');
            } catch (UserAlreadyInTeam) {
            }
        }

        $this->assertSame(1, $this->orgRoles($user)->count());

        // A sibling chain is fine, and so is adding the same org role again.
        $sales->addUser($user, $this->south->id);
        $sales->addUser($user, $this->south->id);

        $this->assertSame(2, $this->orgRoles($user)->count());
    }

    public function testAHomeOrgRoleExcludesEveryOtherOne(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $user = User::factory()->create();
        $ops->addUser($user, $this->north->id);

        $this->expectException(UserAlreadyInTeam::class);

        AclTeam::create(['name' => 'Sales'])->addUser($user);
    }

    public function testRemovingAnOrgRoleDeletesItsRows(): void
    {
        [$ops, $user] = $this->ops();

        $this->assertSame(1, $this->rows($user, $this->north));

        $ops->removeUser($user, $this->north->id);

        $this->assertSame(0, $this->orgRoles($user)->count());
        $this->assertSame([], $ops->memberKeys());
    }

    public function testRemovingOneOfATeamsOrgRolesKeepsTheOthers(): void
    {
        [$ops, $user] = $this->ops();
        $ops->addUser($user, $this->south->id);

        $this->assertSame(2, $this->orgRoles($user)->count());

        $ops->removeUser($user, [$this->north->id]);

        $this->assertSame(0, $this->rows($user, $this->north));
        $this->assertSame(1, $this->rows($user, $this->south));
        $this->assertTrue($this->canIn($user, $this->south, 'articles.edit'));

        $ops->removeUser($user);
        $this->assertSame(0, $this->orgRoles($user)->count());
    }

    public function testDeletingATeamReleasesItsMembersInEveryWorkspace(): void
    {
        [$ops, $user] = $this->ops();

        $ops->delete();

        $this->assertSame(0, $this->rows($user, Workspace::HOME, $this->north, $this->branchA));
    }

    public function testMovingAWorkspaceChangesWhatAnOrgRoleCoversWithNoWrite(): void
    {
        [, $user] = $this->ops();
        $reach = $this->app->make(Reach::class);

        $this->assertTrue($reach->covers($this->north->id, $this->branchA->id));
        $this->assertTrue($this->canIn($user, $this->branchA, 'articles.edit'));

        $this->branchA->update(['parent_id' => $this->south->id]);

        $this->assertFalse($reach->covers($this->north->id, $this->branchA->id));
        $this->assertFalse($this->canIn($user, $this->branchA, 'articles.edit'));
        $this->assertSame(1, $this->rows($user, $this->north));

        // Renaming moves nothing.
        $this->branchB->update(['name' => 'Branch C']);
        $this->assertTrue($reach->covers($this->north->id, $this->branchB->id));
    }

    public function testMovingAWorkspaceDoesNotRunMoreWritesForMoreTeams(): void
    {
        $writesFor = function (int $teams): int {
            foreach (range(1, $teams) as $number) {
                $team = AclTeam::create(['name' => "Team {$teams}.{$number}"]);
                $team->syncTeamRoles(['editor']);
                $team->addUser(User::factory()->create(), $this->branchB->id);
            }

            $writes = 0;
            DB::listen(function ($query) use (&$writes): void {
                // The tree lock is a row of the database cache store, not a write the move makes for its teams.
                $writes += str_contains($query->sql, 'cache_locks') ? 0 : preg_match('/^(insert|delete|update|savepoint|begin)/i', $query->sql);
            });

            $this->branchB->update(['parent_id' => $this->south->id]);
            $this->branchB->update(['parent_id' => $this->north->id]);

            return $writes;
        };

        $few = $writesFor(1);
        $many = $writesFor(4);

        $this->assertSame($few, $many);
    }

    public function testMovingAWorkspaceNoOrgRoleReachesMarksNothing(): void
    {
        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $writes += preg_match('/^delete from .model_has_roles/i', $query->sql);
        });

        $this->branchB->update(['parent_id' => $this->south->id]);

        $this->assertSame(0, $writes);
    }

    public function testAddingAUserReadsTheTreeInOneQueryPerLookup(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $ops->addUser($user, $this->branchB->id);

        $tree = array_filter($queries, fn (string $sql): bool => str_contains($sql, '"_n"."_rgt"') || str_contains($sql, '"parent_id" from'));

        // The unrelated check reads the workspaces above and beneath with one comparison each, and no query walks a level.
        $this->assertSame([], array_filter($queries, fn (string $sql): bool => str_contains($sql, 'select "parent_id" from')));
        $this->assertLessThanOrEqual(1, count($tree));
    }

    public function testANewWorkspaceIsCoveredByTheOrgRolesAboveIt(): void
    {
        $reach = $this->app->make(Reach::class);

        $branchC = AclWorkspace::create(['name' => 'Branch C', 'parent_id' => $this->north->id]);
        $root = AclWorkspace::create(['name' => 'Root']);

        $this->assertTrue($reach->covers($this->north->id, $branchC->id));
        $this->assertFalse($reach->covers($this->north->id, $root->id));
    }

    public function testDeletingAWorkspaceRemovesWhatWasAssignedAndScopedToIt(): void
    {
        [$ops, $user] = $this->ops();
        $other = User::factory()->create();
        $ops->addUser($other, $this->branchB->id);

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId($this->branchB->id);
        $other->givePermissionTo('articles.view');
        $local = Role::create(['name' => 'local', 'team_id' => $this->branchB->id]);
        $other->assignRole($local);

        $this->assertTrue(DB::table('model_has_roles')->where('team_id', $this->branchB->id)->exists());
        $this->assertTrue(DB::table('model_has_permissions')->where('team_id', $this->branchB->id)->exists());

        $this->branchB->delete();

        $this->assertFalse(DB::table('model_has_roles')->where('team_id', $this->branchB->id)->exists());
        $this->assertFalse(DB::table('model_has_permissions')->where('team_id', $this->branchB->id)->exists());
        $this->assertFalse(Role::query()->where('name', 'local')->exists());
        $this->assertSame(1, $this->rows($user, $this->north));
        $this->assertTrue(User::find($other->id) !== null);
    }

    public function testEveryTeamInheritsTheTenantsGlobalsTeam(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $globals = Teams::globals();

        $this->assertSame('Globals', $globals->name);
        $this->assertSame($globals->id, $ops->inherit_id);
        $this->assertNull($globals->inherit_id);
        $this->assertTrue($globals->is(Teams::globals()));

        $own = AclTeam::create(['name' => 'Own', 'inherit_id' => $ops->id]);
        $this->assertSame($ops->id, $own->inherit_id);
    }

    public function testAGlobalsTeamCreatedByAConcurrentRequestIsReadBack(): void
    {
        $column = Teams::tenantColumn();
        $missed = false;

        // The other request's insert has landed, but this request's lookup missed it.
        DB::table((new AclTeam)->getTable())->insert(['name' => Teams::GLOBALS, ...($column === null ? [] : [$column => Tenant::id()])]);

        AclTeam::addGlobalScope('missed', function ($query) use (&$missed): void {
            if (! $missed) {
                $missed = true;
                $query->whereRaw('1 = 0');
            }
        });

        $globals = Teams::globals();

        $this->assertTrue($missed);
        $this->assertSame(1, AclTeam::query()->withoutGlobalScope('missed')->where('name', Teams::GLOBALS)->count());
        $this->assertTrue($globals->is(Teams::globals()));
    }

    public function testGlobalsRolesReachEveryMembersWorkspace(): void
    {
        Teams::globals()->syncTeamRoles(['viewer']);

        [$ops, $user] = $this->ops();

        $this->requestIn($user, $this->north->id);

        $this->assertTrue($this->canIn($user, $this->north, 'articles.view'));
        $this->assertTrue($this->canIn($user, $this->north, 'articles.edit'));
    }

    public function testTheWorkspaceOptionSetsTheCommandsWorkspace(): void
    {
        $this->artisan('acl:setup', ['--workspace' => $this->north->id])->expectsConfirmation('Proceed with the migration creation?', 'no');

        $this->assertEquals($this->north->id, Workspace::id());
    }

    public function testTheWorkspaceTableExistsAndTheTablesAreNotPartitioned(): void
    {
        $this->assertTrue(Schema::hasTable('acl_workspaces'));
        $this->assertFalse(Schema::hasTable('acl_organizations'));
        $this->assertFalse(Schema::hasColumn('roles', 'workspace_id'));
    }
}
