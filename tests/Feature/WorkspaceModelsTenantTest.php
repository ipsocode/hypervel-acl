<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Tests\Fixtures\Store;
use Ipsocode\Acl\Tests\WorkspaceTestCase;

// The provider registers the partition before defineEnvironment() runs, so the tenant is set here, and the whole column group.
#[WithConfig('acl.tenant', true)]
#[WithConfig('acl.column_names', ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'])]
class WorkspaceModelsTenantTest extends WorkspaceTestCase
{
    protected function setUpInCoroutine(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
    }

    public function testAModelIsAttachedWithinItsTenantAndNotToAnotherTenantsWorkspace(): void
    {
        $theirs = Tenant::run('other', fn () => AclWorkspace::create(['name' => 'Theirs']));
        $ours = Tenant::run('acme', fn () => AclWorkspace::create(['name' => 'Ours']));

        Tenant::run('acme', function () use ($ours, $theirs): void {
            $store = Store::create(['name' => 'Hub']);
            $store->attachToWorkspace($ours);

            $this->assertSame('acme', DB::table(Workspaces::MODEL_TABLE)->value('tenant'));
            $this->assertSame(['Hub'], Store::query()->inWorkspace($ours)->pluck('name')->all());

            try {
                $store->attachToWorkspace($theirs);
                $this->fail('Another tenant\'s workspace should not be found.');
            } catch (ModelNotFoundException) {
                $this->assertSame(1, DB::table(Workspaces::MODEL_TABLE)->count());
            }
        });
    }
}
