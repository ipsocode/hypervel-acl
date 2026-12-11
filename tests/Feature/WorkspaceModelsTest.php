<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tests\Fixtures\ArchivedStore;
use Ipsocode\Acl\Tests\Fixtures\Store;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Ipsocode\Acl\Workspace;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class WorkspaceModelsTest extends WorkspaceTestCase
{
    protected AclWorkspace $corporate;

    protected AclWorkspace $north;

    protected AclWorkspace $branch;

    protected AclWorkspace $south;

    protected AclWorkspace $east;

    protected function setUpInCoroutine(): void
    {
        $this->corporate = AclWorkspace::create(['name' => 'Corporate']);
        $this->north = AclWorkspace::create(['name' => 'North', 'parent_id' => $this->corporate->getKey()]);
        $this->branch = AclWorkspace::create(['name' => 'Branch', 'parent_id' => $this->north->getKey()]);
        $this->south = AclWorkspace::create(['name' => 'South', 'parent_id' => $this->corporate->getKey()]);
        $this->east = AclWorkspace::create(['name' => 'East', 'parent_id' => $this->corporate->getKey()]);

        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
    }

    /**
     * @return list<string>
     */
    protected function storesIn(AclWorkspace $workspace): array
    {
        return Store::query()->inWorkspace($workspace)->orderBy('name')->pluck('name')->all();
    }

    public function testAModelInTwoBranchesIsInBothAndInEachAncestor(): void
    {
        $store = Store::create(['name' => 'Hub']);
        $store->attachToWorkspace($this->branch);
        $store->attachToWorkspace($this->south->getKey());

        $this->assertSame(['Hub'], $this->storesIn($this->branch));
        $this->assertSame(['Hub'], $this->storesIn($this->north));
        $this->assertSame(['Hub'], $this->storesIn($this->south));
        $this->assertSame(['Hub'], $this->storesIn($this->corporate));
        $this->assertSame([], $this->storesIn($this->east));
    }

    public function testAttachingTwiceKeepsOneRowAndDetachingAndSyncingChangeTheSet(): void
    {
        $store = Store::create(['name' => 'Hub']);

        $store->attachToWorkspace($this->north);
        $store->attachToWorkspace($this->north);
        $this->assertSame(1, DB::table(Workspaces::MODEL_TABLE)->count());

        $store->syncWorkspaces([$this->south, $this->east->getKey()]);
        $this->assertEqualsCanonicalizing([$this->south->getKey(), $this->east->getKey()], $store->workspaces()->pluck('acl_workspaces.id')->all());

        $store->detachFromWorkspace($this->south);
        $this->assertSame([$this->east->getKey()], $store->workspaces()->pluck('acl_workspaces.id')->all());
    }

    public function testTheCurrentWorkspaceFollowsWorkspaceRun(): void
    {
        $north = Store::create(['name' => 'North store']);
        $south = Store::create(['name' => 'South store']);
        $north->attachToWorkspace($this->north);
        $south->attachToWorkspace($this->south);

        $names = fn (): array => Store::query()->inCurrentWorkspace()->orderBy('name')->pluck('name')->all();

        $this->assertSame(['North store', 'South store'], $names());
        $this->assertSame(['North store'], Workspace::run($this->north->getKey(), $names));
        $this->assertSame(['South store'], Workspace::run($this->south->getKey(), $names));
    }

    public function testTheScopeIsOneSubqueryAndRunsNoQueryOfItsOwn(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $query = Store::query()->inWorkspace($this->north->getKey());

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame(1, substr_count(strtolower($query->toSql()), 'exists'));
    }

    public function testDeletingTheWorkspaceOrTheModelRemovesItsRows(): void
    {
        [$one, $two] = [Store::create(['name' => 'One']), Store::create(['name' => 'Two'])];
        $one->attachToWorkspace($this->east);
        $two->attachToWorkspace($this->south);

        $this->east->delete();
        $this->assertSame(0, DB::table(Workspaces::MODEL_TABLE)->where('model_id', $one->id)->count());

        $two->delete();
        $this->assertSame(0, DB::table(Workspaces::MODEL_TABLE)->count());
    }

    public function testASoftDeletedModelKeepsItsWorkspacesUntilItIsForceDeleted(): void
    {
        $store = ArchivedStore::create(['name' => 'Old']);
        $store->attachToWorkspace($this->north);

        $store->delete();
        $this->assertSame(1, DB::table(Workspaces::MODEL_TABLE)->count());

        $store->restore();
        $store->forceDelete();
        $this->assertSame(0, DB::table(Workspaces::MODEL_TABLE)->count());
    }

    public function testAttachingAndDetachingLeaveThePermissionCacheAlone(): void
    {
        (new AclSeeder)->run();
        $user = User::factory()->create();

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->east->getKey());
        $user->can('articles.view');

        $store = $registrar->getCacheStore();
        $token = $store->get('hypervel.permission.cache.model.token');
        $catalog = $store->get($registrar->getCacheKey());

        $model = Store::create(['name' => 'Hub']);
        $model->attachToWorkspace($this->north);
        $model->detachFromWorkspace($this->north);

        $this->assertSame($token, $store->get('hypervel.permission.cache.model.token'));
        $this->assertSame($catalog, $store->get($registrar->getCacheKey()));
    }

    public function testAWorkspaceThatDoesNotExistCannotBeAttached(): void
    {
        $this->expectException(ModelNotFoundException::class);

        Store::create(['name' => 'Hub'])->attachToWorkspace(987654);
    }
}
