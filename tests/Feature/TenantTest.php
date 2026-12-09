<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Permission\Exceptions\PermissionPartitionNotResolved;
use Hypervel\Permission\Exceptions\PermissionPartitionViolation;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Http\Controllers\TeamController;
use Ipsocode\Acl\Http\Middleware\ResolveAcl;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\Permission;
use Ipsocode\Acl\Models\Role;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

use function Hypervel\Coroutine\parallel;

// The partition is registered while the providers register, before defineEnvironment() runs.
// The package merges its defaults one level deep, so the column names are set whole.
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
        $user->forceFill(['tenant' => $tenant])->save();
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

    public function testTheTenantIsTheFrameworksPartition(): void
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
        foreach ([fn () => Role::create(['name' => 'auditor']), fn () => Permission::create(['name' => 'reports.view']), fn () => Role::query()->count(), fn () => (new AclSeeder)->run()] as $run) {
            try {
                $run();
                $this->fail('A role or permission was read or written without a tenant.');
            } catch (PermissionPartitionNotResolved $e) {
                $this->assertStringContainsString('`tenant`', $e->getMessage());
            }
        }

        try {
            AclTeam::create(['name' => 'Ops']);
            $this->fail('A team was created without a tenant.');
        } catch (LogicException $e) {
            $this->assertStringStartsWith('acl.tenant is on, so this needs a tenant', $e->getMessage());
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
        $this->assertStringContainsString(':partition:', $acme);
    }

    public function testARoleChangeInOneTenantLeavesAnothersCatalogCached(): void
    {
        $this->seedTenants('acme', 'globex');

        [$acmeTeam, $acmeUser] = $this->member('acme', ['viewer']);
        [$globexTeam, $globexUser] = $this->member('globex', ['viewer']);

        $registrar = $this->app->make(PermissionRegistrar::class);
        $store = $registrar->getCacheStore();

        $this->assertFalse($this->can($acmeUser, $acmeTeam, 'reports.view'));
        $this->assertFalse($this->can($globexUser, $globexTeam, 'reports.view'));

        $globex = Tenant::run('globex', fn () => $registrar->getCacheKey());
        $acme = Tenant::run('acme', fn () => $registrar->getCacheKey());
        $this->assertNotNull($store->get($globex));
        $this->assertNotNull($store->get($acme));

        Tenant::run('acme', fn () => Role::findByName('viewer')->givePermissionTo(Permission::create(['name' => 'reports.view'])));

        $this->assertNull($store->get($acme));
        $this->assertNotNull($store->get($globex));
        $this->assertTrue($this->can($acmeUser, $acmeTeam, 'reports.view'));
        $this->assertFalse($this->can($globexUser, $globexTeam, 'reports.view'));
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
        $globex = AclTeam::create(['name' => 'Globex', 'tenant' => 'globex']);

        $this->actingAs($admin)->getJson('acl/roles')->assertOk();
        $this->actingAs($admin)->getJson('acl/teams')->assertOk()->assertJsonPath('data.0.name', 'acme team')->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson("acl/teams/{$globex->id}")->assertNotFound();
    }

    public function testAUserOfATenantHoldsOrgRolesOnlyInIt(): void
    {
        $this->seedTenants('acme', 'globex');

        [, $user] = $this->member('acme', ['viewer']);
        $globex = AclTeam::create(['name' => 'Globex', 'tenant' => 'globex']);
        $globex->syncTeamRoles(['viewer']);

        $this->expectException(PermissionPartitionViolation::class);

        $globex->addUser($user);
    }

    public function testAUserWithoutATenantHoldsOrgRolesInAnyTenant(): void
    {
        $this->seedTenants('acme', 'globex');

        $user = User::factory()->create();

        foreach (['acme', 'globex'] as $tenant) {
            $team = AclTeam::create(['name' => "{$tenant} team", 'tenant' => $tenant]);
            $team->syncTeamRoles(['viewer']);
            $team->addUser($user);

            $this->assertSame([(string) $user->id], array_map('strval', $team->memberKeys()));
            $this->assertSame(1, Tenant::run($tenant, fn () => $this->orgRoles($user)->count()));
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

        $user = User::factory()->create();
        $team = AclTeam::create(['name' => 'Ops', 'tenant' => 'acme']);
        $team->syncTeamRoles(['manager']);
        $team->addUser($user);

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
