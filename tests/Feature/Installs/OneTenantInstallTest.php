<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature\Installs;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Permission\PermissionRegistrar;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

/**
 * The first install of installation.md: one tenant, no workspaces, with exactly the settings the page shows.
 */
class OneTenantInstallTest extends TestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->get('config');

        $config->set('permission.events_enabled', true);
        $config->set('permission.teams', false);
        $config->set('acl.workspace', false);
        $config->set('acl.tenant', false);
    }

    public function testAMemberHoldsTheirTeamsPermissionsWithNoWorkspaceAndNoTenant(): void
    {
        (new AclSeeder)->run();

        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        $this->assertTrue(User::find($user->id)->can('articles.edit'));
        $this->assertFalse(User::find($user->id)->can('acl.roles.update'));
    }
}
