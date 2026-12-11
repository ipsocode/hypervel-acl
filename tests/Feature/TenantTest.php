<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Permission\Exceptions\PermissionPartitionNotResolved;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Http\Controllers\TeamController;
use Ipsocode\Acl\Http\Middleware\ResolveAcl;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\Fixtures\PartitionedUser;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

use function Hypervel\Coroutine\parallel;

// The provider registers the partition before defineEnvironment() runs, so the tenant is set here, and the whole column group, which a partial value would replace.
#[WithConfig('acl.tenant', true)]
#[WithConfig('acl.column_names', ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'])]
class TenantTest extends TestCase
{
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../Fixtures/tenant-migrations');
    }

    /**
     * Seed the role catalog of each tenant.
     */
    protected function seedTenants(string ...$tenants): void
    {
        foreach ($tenants as $tenant) {
            Tenant::run($tenant, fn () => (new AclSeeder)->run());
        }
    }

    /**
     * Create a team of a tenant holding the given roles, and a user of the tenant in it.
     *
     * @param list<string> $roles
     * @return array{AclTeam, User}
     */
    protected function member(string $tenant, array $roles): array
    {
        $team = AclTeam::create(['name' => "{$tenant} team", 'tenant' => $tenant]);
        $team->syncTeamRoles($roles);

        $user = User::factory()->create();
        $user->forceFill(['home_tenant' => $tenant])->save();
        $team->addUser($user);

        return [$team, $user];
    }

    /**
     * Check a permission as the user, in the team's tenant and as the team.
     */
    protected function can(User $user, AclTeam $team, string $permission): bool
    {
        return Tenant::run($team->tenant(), function () use ($user, $permission): bool {
            $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

            return User::find($user->id)->can($permission);
        });
    }

    public function testATeamInheritedByAnotherTenantsTeamCannotBeDeleted(): void
    {
        $this->seedTenants('acme');

        [$team] = $this->member('acme', ['manager']);
        $lead = AclTeam::create(['name' => 'Lead', 'tenant' => 'acme']);
        AclTeam::create(['name' => 'Other lead', 'tenant' => 'other', 'inherit_id' => $lead->id]);

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        try {
            Tenant::run('acme', fn () => $this->app->make(TeamController::class)->destroy($lead->id));
            $this->fail('The inherited team was deleted.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertNotNull(AclTeam::query()->withoutGlobalScope('acl_tenant')->find($lead->id));
    }

    public function testTheTenantColumnIsOnThePermissionAndTeamTables(): void
    {
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'acl_teams'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant'), $table);
        }

        $this->assertSame('acme', AclTeam::create(['name' => 'Ops', 'tenant' => 'acme'])->tenant());
    }

    public function testTheFrameworkRegistrarPartitionsByTheTenant(): void
    {
        $this->assertSame(PermissionRegistrar::class, $this->app->make(PermissionRegistrar::class)::class);
        $this->assertTrue(PermissionRegistrar::partitioningEnabled());
        $this->assertSame('tenant', PermissionRegistrar::partitionColumn());
    }

    public function testRunRestoresThePreviousTenant(): void
    {
        $this->assertFalse(Tenant::check());

        Tenant::run('acme', function (): void {
            $this->assertSame('acme', Tenant::id());
            Tenant::run('globex', fn () => $this->assertSame('globex', Tenant::id()));
            $this->assertSame('acme', Tenant::id());
            $this->assertSame('ran', Tenant::run(null, fn () => 'ran'));
        });

        $this->assertNull(Tenant::id());

        try {
            Tenant::run('acme', fn () => throw new RuntimeException('failed'));
        } catch (RuntimeException) {
        }

        $this->assertNull(Tenant::id());
    }

    public function testTenantsAreIsolatedBetweenCoroutines(): void
    {
        [$acme, $globex] = parallel([
            function (): int|string|null {
                Tenant::set('acme');
                usleep(5000);

                return Tenant::id();
            },
            function (): int|string|null {
                Tenant::set('globex');
                usleep(5000);

                return Tenant::id();
            },
        ]);

        $this->assertSame('acme', $acme);
        $this->assertSame('globex', $globex);
    }

    public function testRolesAndPermissionsAreScopedToTheTenant(): void
    {
        $this->seedTenants('acme');

        Tenant::run('acme', function (): void {
            Role::create(['name' => 'auditor', 'team_id' => null]);
            Permission::create(['name' => 'reports.view']);
        });

        $this->assertSame('acme', Tenant::run('acme', fn () => Role::query()->where('name', 'auditor')->value('tenant')));
        $this->assertFalse(Tenant::run('globex', fn () => Role::query()->where('name', 'auditor')->exists()));
        $this->assertFalse(Tenant::run('globex', fn () => Permission::query()->where('name', 'reports.view')->exists()));

        // The catalog seeded for acme is acme's alone.
        $this->assertTrue(Tenant::run('acme', fn () => Role::query()->where('name', 'viewer')->exists()));
        $this->assertFalse(Tenant::run('globex', fn () => Role::query()->where('name', 'viewer')->exists()));
    }

    public function testNothingIsCreatedWithoutATenant(): void
    {
        // The framework's partition refuses the roles and permissions, the package's scope the rest.
        foreach ([fn () => Role::create(['name' => 'auditor']), fn () => Permission::create(['name' => 'reports.view']), fn () => Role::query()->count(), fn () => Permission::query()->exists(), fn () => (new AclSeeder)->run()] as $run) {
            try {
                $run();
                $this->fail('A role or permission was reached without a tenant.');
            } catch (PermissionPartitionNotResolved) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([fn () => AclTeam::create(['name' => 'Ops'])] as $create) {
            try {
                $create();
                $this->fail('A row was created without a tenant.');
            } catch (LogicException $e) {
                $this->assertStringStartsWith('acl.tenant is on, so this needs a tenant', $e->getMessage());
            }
        }

        $this->assertSame(0, DB::table('roles')->count() + DB::table('permissions')->count() + DB::table('acl_teams')->count());
    }

    public function testEachTenantChecksAgainstItsOwnCatalog(): void
    {
        $this->seedTenants('acme', 'globex');

        foreach (['acme' => 'reports.view', 'globex' => 'invoices.view'] as $tenant => $permission) {
            Tenant::run($tenant, function () use ($permission): void {
                Role::create(['name' => 'auditor', 'team_id' => null])->givePermissionTo(Permission::create(['name' => $permission]));
            });
        }

        [$acmeTeam, $acmeUser] = $this->member('acme', ['auditor']);
        [$globexTeam, $globexUser] = $this->member('globex', ['auditor']);

        // Acme's catalog is loaded and cached first; globex must still see its own.
        $this->assertTrue($this->can($acmeUser, $acmeTeam, 'reports.view'));
        $this->assertTrue($this->can($globexUser, $globexTeam, 'invoices.view'));
        $this->assertFalse($this->can($globexUser, $globexTeam, 'reports.view'));
        $this->assertFalse($this->can($acmeUser, $acmeTeam, 'invoices.view'));
    }

    public function testEachTenantHasItsOwnCacheKey(): void
    {
        $registrar = $this->app->make(PermissionRegistrar::class);

        $acme = Tenant::run('acme', fn () => $registrar->getCacheKey());
        $globex = Tenant::run('globex', fn () => $registrar->getCacheKey());

        $this->assertNotSame($acme, $globex);
    }

    public function testAChangeInOneTenantIsSeenThere(): void
    {
        $this->seedTenants('acme');

        [$team, $user] = $this->member('acme', ['viewer']);

        $this->assertFalse($this->can($user, $team, 'reports.view'));

        Tenant::run('acme', fn () => Role::findByName('viewer')->givePermissionTo(Permission::create(['name' => 'reports.view'])));

        $this->assertTrue($this->can($user, $team, 'reports.view'));
    }

    public function testTeamsAreScopedAndStampedWithTheTenant(): void
    {
        $acme = Tenant::run('acme', fn () => AclTeam::create(['name' => 'Ops']));
        AclTeam::create(['name' => 'Sales', 'tenant' => 'globex']);

        $this->assertSame('acme', $acme->tenant());
        $this->assertSame(['Ops'], Tenant::run('acme', fn () => AclTeam::query()->pluck('name')->all()));
        $this->assertSame(['Sales'], Tenant::run('globex', fn () => AclTeam::query()->pluck('name')->all()));
    }

    public function testAUserIsInOneTeamPerTenantButOneInEachTenant(): void
    {
        $this->seedTenants('acme', 'globex');

        $acme = AclTeam::create(['name' => 'Ops', 'tenant' => 'acme']);
        $acmeSales = AclTeam::create(['name' => 'Sales', 'tenant' => 'acme']);
        $globex = AclTeam::create(['name' => 'Ops', 'tenant' => 'globex']);
        $user = User::factory()->create();

        foreach ([$acme, $acmeSales, $globex] as $team) {
            $team->syncTeamRoles(['viewer']);
        }

        $acme->addUser($user);
        $globex->addUser($user);

        // Acting in globex does not hide the user's acme team from the rule.
        $this->expectException(UserAlreadyInTeam::class);
        Tenant::run('globex', fn () => $acmeSales->addUser($user));
    }

    public function testTheMiddlewareActsInTheUsersTenant(): void
    {
        $this->seedTenants('acme', 'globex');

        [$admins, $admin] = $this->member('acme', ['manager']);

        // The admin is in a globex team too; acting in acme picks the acme one.
        $globex = AclTeam::create(['name' => 'Globex', 'tenant' => 'globex']);
        $globex->syncTeamRoles(['viewer']);
        $globex->addUser($admin);

        $this->actingAs($admin)->getJson('acl/roles')->assertOk();
        $this->actingAs($admin)->getJson('acl/teams')->assertOk()->assertJsonPath('data.0.name', 'acme team')->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson("acl/teams/{$globex->id}")->assertNotFound();
    }

    public function testAUserRowThatNamesATenantIsRefusedAnOrgRoleInAnotherOne(): void
    {
        $this->seedTenants('acme', 'globex');

        $user = PartitionedUser::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret', 'tenant' => 'acme']);
        $this->assertSame('acme', $user->tenantKey());

        $acme = AclTeam::create(['name' => 'Acme team', 'tenant' => 'acme']);
        $acme->syncTeamRoles(['viewer']);
        $acme->addUser($user);

        $globex = AclTeam::create(['name' => 'Globex team', 'tenant' => 'globex']);
        $globex->syncTeamRoles(['viewer']);

        $this->expectException(PermissionPartitionViolation::class);
        $globex->addUser($user);
    }

    /**
     * Run a request of the user through ResolveAcl with the session, naming a tenant in the header when given, and get the tenant it acts in.
     */
    protected function actsIn(User $user, mixed $session, ?string $header = null): int|string|null
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $request->setHypervelSession($session);
        $header === null || $request->headers->set('X-Tenant', $header);

        Tenant::set(null);
        $this->app->make(ResolveAcl::class)->handle($request, fn (): Response => new Response);

        return Tenant::id();
    }

    /**
     * Make the user, whose home tenant is acme, a member of a team in each of the tenants.
     *
     * @return array{User, AclTeam, AclTeam}
     */
    protected function memberOfTwoTenants(): array
    {
        $this->seedTenants('acme', 'globex');

        [$acme, $user] = $this->member('acme', ['manager']);
        $globex = AclTeam::create(['name' => 'Globex', 'tenant' => 'globex']);
        $globex->syncTeamRoles(['viewer']);
        $globex->addUser($user);

        return [$user, $acme, $globex];
    }

    public function testTheReachListsTheTenantsOfAUserAndTheOrgRolesOfTheCurrentOne(): void
    {
        [$user, $acme, $globex] = $this->memberOfTwoTenants();

        $this->actingAs($user)->getJson('acl/reach')->assertOk()
            ->assertJsonPath('data.tenants', ['acme', 'globex'])
            ->assertJsonPath('data.switch', ['tenant' => true, 'workspace' => false])
            ->assertJsonPath('data.current', ['tenant' => 'acme', 'workspace' => null, 'team' => $acme->id])
            ->assertJsonCount(1, 'data.org_roles')
            ->assertJsonPath('data.org_roles.0.team', ['id' => $acme->id, 'name' => 'acme team'])
            ->assertJsonPath('data.org_roles.0.workspace', null)
            ->assertJsonPath('data.workspaces', []);
    }

    public function testAUserSwitchesTenantAndTheSelectionLastsForTheSession(): void
    {
        [$user] = $this->memberOfTwoTenants();
        $session = $this->app->make('session')->driver();

        $this->assertSame('acme', $this->actsIn($user, $session));
        $this->assertSame('globex', $this->actsIn($user, $session, 'globex'));
        $this->assertSame('globex', $this->actsIn($user, $session));

        $session->flush();

        $this->assertSame('acme', $this->actsIn($user, $session));
    }

    public function testATenantWithoutAnOrgRoleIsRefusedAndTheSelectionStays(): void
    {
        [$user] = $this->memberOfTwoTenants();
        $session = $this->app->make('session')->driver();

        $this->actsIn($user, $session, 'globex');

        try {
            $this->actsIn($user, $session, 'initech');
            $this->fail('A tenant without an org role was accepted.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame('globex', $this->actsIn($user, $session));
    }

    public function testASelectionTheUserNoLongerHoldsIsForgotten(): void
    {
        [$user, , $globex] = $this->memberOfTwoTenants();
        $session = $this->app->make('session')->driver();

        $this->actsIn($user, $session, 'globex');
        $globex->removeUser($user);

        $this->assertSame('acme', $this->actsIn($user, $session));
        $this->assertNull($session->get('acl:tenant'));
    }

    public function testAnEmptyHeaderForgetsTheSelection(): void
    {
        [$user] = $this->memberOfTwoTenants();
        $session = $this->app->make('session')->driver();

        $this->actsIn($user, $session, 'globex');

        $this->assertSame('acme', $this->actsIn($user, $session, ''));
        $this->assertNull($session->get('acl:tenant'));
    }

    public function testSwitchingTenantForgetsTheWorkspaceSelection(): void
    {
        [$user] = $this->memberOfTwoTenants();
        $session = $this->app->make('session')->driver();
        $session->put('acl:workspace', 'north');

        // Naming the tenant the user already acts in keeps it.
        $this->actsIn($user, $session, 'acme');
        $this->assertSame('north', $session->get('acl:workspace'));

        $this->actsIn($user, $session, 'globex');
        $this->assertNull($session->get('acl:workspace'));
    }

    public function testAUserWithNoHomeTenantActsInTheOnlyTenantTheyHoldARoleIn(): void
    {
        $this->seedTenants('acme', 'globex');

        $user = User::factory()->create();
        $team = AclTeam::create(['name' => 'Ops', 'tenant' => 'acme']);
        $team->syncTeamRoles(['manager']);
        $team->addUser($user);

        $session = $this->app->make('session')->driver();

        $this->assertSame('acme', $this->actsIn($user, $session));

        $globex = AclTeam::create(['name' => 'Globex', 'tenant' => 'globex']);
        $globex->syncTeamRoles(['viewer']);
        $globex->addUser($user);

        try {
            $this->actsIn($user, $session);
            $this->fail('A tenant was chosen for a user who holds roles in two.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame('globex', $this->actsIn($user, $session, 'globex'));
    }

    public function testTenantsOfRunsOneQueryWhicheverTenantIsCurrent(): void
    {
        [$user] = $this->memberOfTwoTenants();

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            ++$queries;
        });

        $answers = [
            Tenant::run('acme', fn () => Teams::tenantsOf($user)),
            Tenant::run('globex', fn () => Teams::tenantsOf($user)),
            Teams::tenantsOf($user),
        ];

        $this->assertSame(3, $queries);

        foreach ($answers as $answer) {
            $this->assertEqualsCanonicalizing(['acme', 'globex'], $answer);
        }
    }

    public function testAUserModelWithoutHasTenantIsRefusedUnderTenants(): void
    {
        $user = new class extends Model {
        };
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('acl.tenant needs the user model to use the HasTenant trait.');

        $this->app->make(ResolveAcl::class)->handle($request, fn (): Response => new Response);
    }

    public function testAUserWithoutATenantGetsA403(): void
    {
        $this->seedTenants('acme');

        // No home tenant, and no org role in any tenant: none can be told.
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('acl/teams')->assertForbidden()->assertJsonPath('message', 'The user has no tenant.');
        $this->assertFalse(Tenant::check());
    }

    public function testTheApiStaysInTheCurrentTenant(): void
    {
        $this->seedTenants('acme');

        [$admins, $admin] = $this->member('acme', ['manager']);
        $foreign = AclTeam::create(['name' => 'Admins', 'tenant' => 'globex']);

        $this->actingAs($admin);

        $this->postJson('acl/teams', ['name' => 'Ops', 'tenant' => 'globex'])->assertCreated()->assertJsonPath('data.tenant', 'acme');
        $this->getJson('acl/teams')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("acl/teams/{$foreign->id}")->assertNotFound();
        $this->postJson('acl/teams', ['name' => 'Bad', 'inherit_id' => $foreign->id])->assertUnprocessable();
    }

    public function testUpdatingATeamNeedsNoLookupOfTheCurrentTeam(): void
    {
        $this->seedTenants('acme');

        [$admins, $admin] = $this->member('acme', ['manager']);
        $ops = AclTeam::create(['name' => 'Ops', 'tenant' => 'acme']);

        $this->actingAs($admin);

        $grammar = DB::connection()->getQueryGrammar();
        $fragment = 'where (' . $grammar->wrap((new AclTeam)->getTable() . '.id') . ' = ?)';

        $lookups = 0;
        DB::listen(function ($query) use ($admins, $fragment, &$lookups): void {
            $lookups += (int) ($query->bindings === [$admins->id, 'acme'] && str_contains($query->sql, $fragment));
        });

        $this->putJson("acl/teams/{$ops->id}", ['name' => 'Operations'])->assertOk()->assertJsonPath('data.tenant', 'acme');

        // The form request and the controller take the tenant from the request, not from a team.
        $this->assertSame(0, $lookups);
    }

    public function testTheSameCatalogCanBeSeededForEveryTenant(): void
    {
        foreach (['acme', 'globex'] as $tenant) {
            Tenant::run($tenant, fn () => (new AclSeeder)->run());
        }

        foreach (['acme', 'globex'] as $tenant) {
            $this->assertTrue(Tenant::run($tenant, fn () => Role::query()->where('name', 'viewer')->where('tenant', $tenant)->exists()), $tenant);
        }

        $this->assertSame(2, Role::query()->withoutGlobalScopes()->where('name', 'viewer')->count());
    }
}
