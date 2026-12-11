<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Ipsocode\Acl\Models\AclWorkspace;

/**
 * A workspace test case for tests that run queries concurrently. On a server database each coroutine needs a connection of its own, so the test cannot sit inside the one transaction RefreshDatabase shares; DatabaseMigrations commits its writes and rebuilds the schema instead.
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

        // A server driver yields on each query, so concurrent coroutines need a connection each; the SQLite driver
        // never yields mid-query, so there they share the one connection.
        if ($config->get($connection . '.driver') !== 'sqlite') {
            $config->set($connection . '.pool.testing_enabled', true);
        }
    }
}
