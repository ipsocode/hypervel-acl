<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Tests\Fixtures\UuidStore;
use Ipsocode\Acl\Tests\WorkspaceTestCase;

class WorkspaceModelsUuidTest extends WorkspaceTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->get('config')->set('acl.key_type', 'uuid');
    }

    protected function setUpInCoroutine(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
        });
    }

    public function testAModelWithAUuidKeyCanBeAttachedToAWorkspaceWithOne(): void
    {
        $root = AclWorkspace::create(['name' => 'Root']);
        $north = AclWorkspace::create(['name' => 'North', 'parent_id' => $root->getKey()]);
        $store = UuidStore::create(['name' => 'Hub']);

        $store->attachToWorkspace($north);

        $this->assertIsString($store->getKey());
        $this->assertSame([$store->getKey()], UuidStore::query()->inWorkspace($root)->pluck('id')->all());
    }
}
