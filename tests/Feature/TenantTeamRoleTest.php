<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\Role;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\TestCase;
use Workbench\Database\Seeders\AclSeeder;

class TenantTeamRoleTest extends TestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->get('config')->set('acl.tenant', true);
        $app->get('config')->set('acl.column_names.tenant_foreign_key', 'tenant');
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__ . '/../Fixtures/tenant-migrations');
    }

    public function testATeamRoleBelongsToTheTeamsTenant(): void
    {
        foreach (['north', 'south'] as $tenant) {
            Tenant::run($tenant, fn () => (new AclSeeder)->run());
        }

        $team = AclTeam::create(['name' => 'Ops', 'tenant' => 'north']);
        $team->syncTeamRoles(['editor']);

        // Written from another tenant, the team's own tenant still decides.
        $roles = Tenant::run('south', fn () => $team->fresh()->ownRoleNames());
        $this->assertSame(['editor'], $roles);

        $role = Role::query()->withoutGlobalScopes()->where('name', Teams::roleName($team))->firstOrFail();
        $this->assertSame('north', $role->tenant);
    }
}
