<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\Exceptions\RoleDoesNotExist;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\Fixtures\AppTeam;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class TeamRoleTableTest extends TestCase
{
    protected function setUpInCoroutine(): void
    {
        (new AclSeeder)->run();
    }

    protected function teamRoleNames(AclTeam $team): array
    {
        return DB::table(Teams::TEAM_ROLE_TABLE)
            ->join('roles', 'roles.id', '=', Teams::TEAM_ROLE_TABLE . '.' . Teams::TEAM_ROLE_ROLE)
            ->where(Teams::TEAM_ROLE_TABLE . '.' . Teams::TEAM_ROLE_TEAM, $team->getKey())
            ->orderBy('roles.name')
            ->pluck('roles.name')
            ->all();
    }

    public function testATeamsRolesAreRowsOfTheTeamRoleTable(): void
    {
        $team = AclTeam::create(['name' => 'Ops']);

        $team->syncTeamRoles(['editor', 'viewer']);

        $this->assertSame(['editor', 'viewer'], $this->teamRoleNames($team));
        $this->assertSame(['editor', 'viewer'], collect($team->ownRoleNames())->sort()->values()->all());
        $this->assertSame(0, DB::table('model_has_roles')->where('model_type', $team->getMorphClass())->count());

        $team->syncTeamRoles(['viewer']);

        $this->assertSame(['viewer'], $this->teamRoleNames($team));

        $team->syncTeamRoles([]);

        $this->assertSame([], $this->teamRoleNames($team));
    }

    public function testASyncNamingAnUnknownRoleFailsAndChangesNothing(): void
    {
        $team = AclTeam::create(['name' => 'Ops']);
        $team->syncTeamRoles(['editor']);

        try {
            $team->syncTeamRoles(['viewer', 'nobody']);
            $this->fail('A role that does not exist was accepted.');
        } catch (RoleDoesNotExist $exception) {
            $this->assertStringContainsString('nobody', $exception->getMessage());
        }

        $this->assertSame(['editor'], $this->teamRoleNames($team));
    }

    public function testARoleOfAGuardOutsideTheConfiguredOnesIsRefused(): void
    {
        $this->app->make(PermissionRegistrar::class)->getRoleClass()::query()->create(['name' => 'api-only', 'guard_name' => 'api']);

        $this->expectException(RoleDoesNotExist::class);

        AclTeam::create(['name' => 'Ops'])->syncTeamRoles(['api-only']);
    }

    public function testDeletingARoleTakesItFromTheTeamsAndTheirMembers(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor', 'viewer']);

        $user = User::factory()->create();
        $ops->addUser($user);

        Role::query()->where('name', 'editor')->firstOrFail()->delete();

        $this->assertSame(['viewer'], $this->teamRoleNames($ops));
        $this->assertSame(['viewer'], $ops->ownRoleNames());

        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);

        $this->assertTrue(User::find($user->id)->can('articles.view'));
        $this->assertFalse(User::find($user->id)->can('articles.edit'));
    }

    public function testDeletingATeamDeletesItsRoleRows(): void
    {
        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);

        $ops->delete();

        $this->assertSame(0, DB::table(Teams::TEAM_ROLE_TABLE)->count());
    }

    public function testTheStubCreatesTheTableForAnApplicationsTeamModel(): void
    {
        config(['acl.models.team' => AppTeam::class]);

        Schema::dropIfExists(Teams::TEAM_ROLE_TABLE);
        Schema::create('app_teams', fn (Blueprint $table) => $table->id() && $table->string('name'));

        $stub = require __DIR__ . '/../../database/migrations/create_acl_team_role_table.php.stub';
        $stub->up();

        $this->assertTrue(Schema::hasColumns(Teams::TEAM_ROLE_TABLE, ['team_id', 'role_id']));

        $foreign = Schema::getForeignKeys(Teams::TEAM_ROLE_TABLE);

        $this->assertEqualsCanonicalizing(['app_teams', 'roles'], array_column($foreign, 'foreign_table'));

        $stub->down();

        $this->assertFalse(Schema::hasTable(Teams::TEAM_ROLE_TABLE));
    }

    public function testStatusListsTheStubOnlyForAnApplicationsTeamModel(): void
    {
        $this->artisan('acl:status')->doesntExpectOutputToContain('create_acl_team_role_table')->assertExitCode(0);

        config(['acl.models.team' => AppTeam::class]);

        $this->artisan('acl:status')->expectsOutputToContain('create_acl_team_role_table')->run();
    }
}
