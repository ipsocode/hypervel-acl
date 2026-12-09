<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Ipsocode\Acl\Workspaces\Reach;
use LogicException;

use function Hypervel\Coroutine\parallel;

// The partition is registered while the providers register, before defineEnvironment() runs.
// The package merges its defaults one level deep, so the column names are set whole.
#[WithConfig('acl.tenant', true)]
#[WithConfig('acl.column_names', ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'])]
class WorkspaceTenantTest extends WorkspaceTestCase
{
    public function testAWorkspaceOfAnotherTenantDoesNotExist(): void
    {
        $theirs = Tenant::run('other', fn () => AclWorkspace::create(['name' => 'Theirs']));
        $reach = $this->app->make(Reach::class);

        $this->assertSame('other', $theirs->tenant);

        $this->assertFalse(Tenant::run('acme', fn () => $reach->exists($theirs->id)));
        $this->assertTrue(Tenant::run('other', fn () => $reach->exists($theirs->id)));

        // A caller outside a request, with no tenant, reaches every workspace.
        $this->assertTrue($reach->exists($theirs->id));
    }

    public function testAWorkspaceCannotBeCreatedWithoutATenant(): void
    {
        $this->expectException(LogicException::class);

        AclWorkspace::create(['name' => 'Shared']);
    }

    public function testWorkspacesBeneathOneAreFoundWithinItsTenantsTree(): void
    {
        $top = Tenant::run('acme', fn () => AclWorkspace::create(['name' => 'Top']));
        $child = Tenant::run('acme', fn () => AclWorkspace::create(['name' => 'Child', 'parent_id' => $top->id]));

        $beneath = Tenant::run('acme', fn () => $this->app->make(Reach::class)->beneath($top->id));
        $other = Tenant::run('other', fn () => $this->app->make(Reach::class)->beneath($top->id));

        $this->assertEqualsCanonicalizing([$top->id, $child->id], $beneath);
        $this->assertSame([], $other);
    }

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

    public function testAWorkspaceCannotBeMovedBeneathAnotherTenantsWorkspace(): void
    {
        $ours = Tenant::run('acme', fn () => AclWorkspace::create(['name' => 'Ours']));
        $theirs = Tenant::run('other', fn () => AclWorkspace::create(['name' => 'Theirs']));

        $this->expectException(ModelNotFoundException::class);

        Tenant::run('acme', fn () => $ours->update(['parent_id' => $theirs->id]));
    }

    public function testEachTenantsTreeIsCheckedOnItsOwn(): void
    {
        $top = Tenant::run('acme', fn () => AclWorkspace::create(['name' => 'Top']));
        Tenant::run('acme', fn () => AclWorkspace::create(['name' => 'Child', 'parent_id' => $top->id]));
        Tenant::run('other', fn () => AclWorkspace::create(['name' => 'Top']));

        DB::table('acl_workspaces')->where('tenant', 'other')->update(['_rgt' => 99]);

        $this->assertSame(0, AclWorkspace::scoped(['tenant' => 'acme'])->getTotalErrors());
        $this->assertGreaterThan(0, AclWorkspace::scoped(['tenant' => 'other'])->getTotalErrors());
    }
}
