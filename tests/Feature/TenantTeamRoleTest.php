<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\Models\Role;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\TestCase;
use Workbench\Database\Seeders\AclSeeder;

// The provider registers the partition before defineEnvironment() runs, so the tenant is set here, and the whole column group, which a partial value would replace.
#[WithConfig('acl.tenant', true)]
#[WithConfig('acl.column_names', ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'])]
class TenantTeamRoleTest extends TestCase
{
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
