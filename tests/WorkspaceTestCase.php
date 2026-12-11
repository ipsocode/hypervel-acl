<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests;

use Hypervel\Contracts\Foundation\Application;
use Ipsocode\Acl\Models\AclWorkspace;

/**
 * A test case with workspaces on: an org role is held in a workspace, the framework's team.
 */
abstract class WorkspaceTestCase extends TestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->get('config');

        $config->set('permission.teams', true);
        $config->set('acl.workspace', true);
        $config->set('acl.models.workspace', AclWorkspace::class);
        $config->set('permission.models.team', AclWorkspace::class);
    }
}
