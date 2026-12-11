<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Ipsocode\Acl\Models\AclWorkspace;

/**
 * A workspace test case for tests that run queries concurrently. Each coroutine needs a connection of its own, so the test cannot sit inside the one transaction RefreshDatabase shares; DatabaseMigrations commits its writes and rebuilds the schema instead.
 */
abstract class ConcurrentWorkspaceTestCase extends AclTestCase
{
    use DatabaseMigrations;

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->get('config');

        $config->set('permission.teams', true);
        $config->set('acl.workspace', true);
        $config->set('acl.models.workspace', AclWorkspace::class);
        $config->set('permission.models.team', AclWorkspace::class);

        $connection = 'database.connections.' . $config->get('database.default');

        // SQLite has one writer, and its driver never yields, so coroutines cannot overlap their queries on it.
        if ($config->get($connection . '.driver') === 'sqlite') {
            $this->markTestSkipped('Concurrent queries need a server database.');
        }

        $config->set($connection . '.pool.testing_enabled', true);
    }
}
