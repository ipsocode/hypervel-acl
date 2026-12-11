<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Ipsocode\Acl\Tests\Fixtures\Store;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use LogicException;

class WorkspaceModelsFlatTest extends WorkspaceTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->get('config')->set('acl.models.workspace', null);
    }

    public function testFlatWorkspacesHaveNoModelToAttachTo(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('acl.models.workspace');

        (new Store)->workspaces();
    }
}
