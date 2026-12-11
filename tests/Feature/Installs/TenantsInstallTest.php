<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature\Installs;

use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

/**
 * The third install of installation.md: tenants kept apart by the row partition, with exactly the settings the page shows.
 * The partition is registered while the provider boots, so the settings are given before it does.
 */
#[WithConfig('permission.events_enabled', true)]
#[WithConfig('permission.teams', false)]
#[WithConfig('acl.tenant', true)]
#[WithConfig('acl.workspace', false)]
#[WithConfig('acl.column_names', ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'])]
class TenantsInstallTest extends TestCase
{
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // What acl:setup generates for the tenant partition.
        $this->loadMigrationsFrom(__DIR__ . '/../../Fixtures/tenant-migrations');
    }

    public function testEachTenantHasItsOwnTeamsAndPermissions(): void
    {
        foreach (['acme', 'globex'] as $tenant) {
            Tenant::run($tenant, fn () => (new AclSeeder)->run());
        }

        $team = Tenant::run('acme', function (): AclTeam {
            $ops = AclTeam::create(['name' => 'Ops']);
            $ops->syncTeamRoles(['editor']);

            return $ops;
        });
        $user = User::factory()->create();
        $team->addUser($user);

        $registrar = $this->app->make(PermissionRegistrar::class);

        Tenant::run('acme', function () use ($registrar, $user): void {
            $registrar->setPermissionsTeamId(Workspace::HOME);
            $this->assertTrue(User::find($user->id)->can('articles.edit'));
            $this->assertSame(['Ops'], AclTeam::query()->pluck('name')->all());
        });

        Tenant::run('globex', function (): void {
            $this->assertSame([], AclTeam::query()->pluck('name')->all());
        });
    }
}
