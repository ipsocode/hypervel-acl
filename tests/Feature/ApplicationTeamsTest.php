<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\AclServiceProvider;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Tests\TestCase;
use LogicException;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class ApplicationTeamsTest extends TestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        // The application uses the framework's teams for itself.
        $app->get('config')->set('permission.teams', true);
    }

    public function testWithWorkspacesOffThePackageNeitherSetsNorClearsThePermissionsTeam(): void
    {
        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(7);

        (new AclSeeder)->run();

        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $this->assertSame(7, DB::table('model_has_roles')->value('team_id'));

        $this->nextRequest($user);

        $this->assertSame(7, $registrar->getPermissionsTeamId());

        $ops->removeUser($user);

        $this->assertSame(0, DB::table('model_has_roles')->count());
        $this->assertSame(7, $registrar->getPermissionsTeamId());
    }

    public function testARoleMadeThroughTheApiIsGlobalWhenTheApplicationUsesTeams(): void
    {
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(7);

        (new AclSeeder)->run();

        $admins = AclTeam::create(['name' => 'Admins']);
        $admin = User::factory()->create();
        $admins->syncTeamRoles(['manager']);
        $admins->addUser($admin);

        $this->actingAs($admin)->postJson('acl/roles', ['name' => 'auditor'])->assertCreated();

        $this->assertNull(DB::table('roles')->where('name', 'auditor')->value('team_id'));
    }

    public function testWorkspacesOnNeedTeamsAndTheWorkspaceModelAsTheTeamModel(): void
    {
        config(['acl.workspace' => true, 'acl.models.workspace' => AclWorkspace::class, 'permission.models.team' => AclWorkspace::class]);
        (new AclServiceProvider($this->app))->assertTeamsConfigured();

        config(['permission.models.team' => null]);

        try {
            (new AclServiceProvider($this->app))->assertTeamsConfigured();
            $this->fail('The team model should have been required.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('permission.models.team', $exception->getMessage());
        }

        config(['permission.teams' => false]);

        $this->expectExceptionMessage('permission.teams');
        (new AclServiceProvider($this->app))->assertTeamsConfigured();
    }

    public function testSetupLeavesThePermissionTeamsAsItFindsThemWithWorkspacesOff(): void
    {
        config(['permission.teams' => false]);

        $this->artisan('acl:setup', ['--pretend' => true])->assertExitCode(0);

        $this->assertFalse(config('permission.teams'));
    }
}
