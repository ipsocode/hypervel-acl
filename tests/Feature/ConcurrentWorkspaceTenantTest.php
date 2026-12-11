<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\ConcurrentWorkspaceTestCase;

use function Hypervel\Coroutine\parallel;

// The provider registers the partition before defineEnvironment() runs, so the tenant is set here, and the whole column group, which a partial value would replace.
#[WithConfig('acl.tenant', true)]
#[WithConfig('acl.column_names', ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'])]
class ConcurrentWorkspaceTenantTest extends ConcurrentWorkspaceTestCase
{
    public function testEachTenantHasItsOwnRoot(): void
    {
        $acme = Tenant::run('acme', fn () => Workspaces::topKey());
        $other = Tenant::run('other', fn () => Workspaces::topKey());

        // Two concurrent requests of different tenants each read their own tenant's root.
        $roots = parallel([
            fn () => Tenant::run('acme', function () {
                usleep(1000);

                return Workspaces::topKey();
            }),
            fn () => Tenant::run('other', function () {
                usleep(1000);

                return Workspaces::topKey();
            }),
        ]);

        $this->assertSame([$acme, $other], $roots);
        $this->assertNotSame($acme, $other);
        $this->assertSame(2, AclWorkspace::query()->withoutGlobalScopes()->whereNull('parent_id')->count());
    }
}
