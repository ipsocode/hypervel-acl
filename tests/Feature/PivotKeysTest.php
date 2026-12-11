<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class PivotKeysTest extends WorkspaceTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->get('config')->set('permission.column_names.team_foreign_key', 'group_id');
    }

    public function testTheOrgRoleWorkspaceColumnTakesTheConfiguredName(): void
    {
        $this->assertTrue(Schema::hasColumn('model_has_roles', 'group_id'));
        $this->assertFalse(Schema::hasColumn('model_has_roles', 'team_id'));

        (new AclSeeder)->run();

        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['viewer']);
        $user = User::factory()->create();

        $ops->addUser($user);
        $this->assertSame([$user->id], $ops->memberKeys());
        $this->assertSame(['viewer'], $this->rolesOf($user, $ops, Workspaces::topKey()));

        $this->nextRequest($user);
        $this->assertSame(Workspaces::topKey(), $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());

        $ops->removeUser($user);
        $this->assertSame([], $ops->memberKeys());
    }
}
