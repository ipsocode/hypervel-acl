<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature\Installs;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Permission\PermissionRegistrar;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Tests\TestCase;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

/**
 * The second install of installation.md: a tree of workspaces, with exactly the settings the page shows.
 */
class WorkspacesInstallTest extends TestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->get('config');

        $config->set('permission.events_enabled', true);
        $config->set('permission.teams', true);
        $config->set('permission.models.team', AclWorkspace::class);
        $config->set('acl.workspace', true);
        $config->set('acl.tenant', false);
        $config->set('acl.models.workspace', AclWorkspace::class);
    }

    public function testAnOrgRoleAppliesInItsWorkspaceAndBeneathIt(): void
    {
        $corporate = AclWorkspace::create(['name' => 'Corporate']);
        $north = AclWorkspace::create(['name' => 'North', 'parent_id' => $corporate->getKey()]);
        $south = AclWorkspace::create(['name' => 'South', 'parent_id' => $corporate->getKey()]);
        (new AclSeeder)->run();

        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();
        $ops->addUser($user, $north->getKey());

        $registrar = $this->app->make(PermissionRegistrar::class);

        $registrar->setPermissionsTeamId($north->getKey());
        $this->assertTrue(User::find($user->id)->can('articles.edit'));

        $registrar->setPermissionsTeamId($south->getKey());
        $this->assertFalse(User::find($user->id)->can('articles.edit'));
    }
}
