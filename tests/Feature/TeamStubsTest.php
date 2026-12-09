<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\Fixtures\AppTeam;
use Ipsocode\Acl\Tests\Fixtures\AppWorkspace;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use RuntimeException;
use Workbench\App\Models\User;

class TeamStubsTest extends TestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->get('config')->set('permission.teams', true);
    }

    protected function appTeams(): void
    {
        config(['acl.models.team' => AppTeam::class, 'acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);

        Schema::create('app_teams', fn (Blueprint $table) => $table->id() && $table->string('name'));
    }

    protected function stub(string $name): object
    {
        return require __DIR__ . "/../../database/migrations/{$name}.php.stub";
    }

    /**
     * Determine whether the database reports a column as nullable.
     */
    protected function nullable(string $table, string $column): bool
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return $definition['nullable'];
            }
        }

        $this->fail("No column {$column} on {$table}.");
    }

    /**
     * Use an application's workspace table with tenants on, without its tenant column.
     */
    protected function appWorkspaces(): void
    {
        config(['acl.models.workspace' => AppWorkspace::class, 'acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);

        Schema::dropIfExists('acl_workspaces');
        Schema::create('acl_workspaces', fn (Blueprint $table) => $table->id() && $table->string('name'));
    }

    public function testTheConfigNamesTheTeamModel(): void
    {
        $this->assertSame('acl_teams', (new AclTeam)->getTable());
        $this->assertTrue(Teams::usesPackageModel());

        config(['acl.models.team' => null]);
        $this->assertSame(AclTeam::class, Teams::model());
        $this->assertTrue(Teams::usesPackageModel());

        config(['acl.models.team' => AppTeam::class]);
        $this->assertFalse(Teams::usesPackageModel());
    }

    public function testInheritanceColumnReferencesTheSameTable(): void
    {
        $this->assertTrue(Schema::hasColumn('acl_teams', 'inherit_id'));

        $parent = AclTeam::create(['name' => 'Parent']);
        $child = AclTeam::create(['name' => 'Child', 'inherit_id' => $parent->id]);

        $this->assertSame($parent->id, $child->fresh()->inherit_id);

        $foreign = Schema::getForeignKeys('acl_teams');
        $this->assertSame('acl_teams', $foreign[0]['foreign_table']);
        $this->assertSame(['inherit_id'], $foreign[0]['columns']);
    }

    public function testTheInheritanceStubAddsTheColumnToTheApplicationsTeamTableOnce(): void
    {
        $this->appTeams();

        $this->stub('add_team_inheritance')->up();
        $this->stub('add_team_inheritance')->up();
        $this->stub('add_team_inheritance')->down();

        $this->assertTrue(Schema::hasColumn('app_teams', 'inherit_id'));
        $this->assertSame('app_teams', Schema::getForeignKeys('app_teams')[0]['foreign_table']);
    }

    public function testTheTenantStubAddsTheColumnToThePermissionAndTeamTables(): void
    {
        $this->appTeams();

        $this->stub('add_tenant_column')->up();
        $this->stub('add_tenant_column')->up();
        $this->stub('add_tenant_column')->down();

        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'app_teams'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant'), $table);
        }
    }

    public function testTheTenantStubRequiresATenantWhereThePackageStampsOne(): void
    {
        $this->appTeams();

        $this->stub('add_tenant_column')->up();

        foreach (['roles', 'permissions', 'app_teams'] as $table) {
            $this->assertFalse($this->nullable($table, 'tenant'), $table);
        }

        foreach (['model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $this->assertTrue($this->nullable($table, 'tenant'), $table);
        }
    }

    public function testTheTenantStubRefusesATableWhoseRowsWouldHaveNoTenant(): void
    {
        $this->appTeams();
        DB::table('app_teams')->insert(['name' => 'Ops']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Table [app_teams] already has rows, which would have no tenant.');

        $this->stub('add_tenant_column')->up();
    }

    public function testTheWorkspaceNestedSetStubRequiresATenant(): void
    {
        $this->appWorkspaces();

        $this->stub('add_workspace_nested_set')->up();

        $this->assertTrue($this->nullable('acl_workspaces', 'parent_id'));
        $this->assertFalse($this->nullable('acl_workspaces', 'tenant'));
    }

    public function testTheWorkspaceNestedSetStubComputesTheBoundsOfEveryTenantsTree(): void
    {
        $this->appWorkspaces();
        Schema::table('acl_workspaces', fn (Blueprint $table) => $table->string('tenant') && $table->unsignedBigInteger('parent_id')->nullable());
        DB::table('acl_workspaces')->insert([
            ['id' => 1, 'name' => 'Corporate', 'tenant' => 'acme', 'parent_id' => null],
            ['id' => 2, 'name' => 'North', 'tenant' => 'acme', 'parent_id' => 1],
            ['id' => 3, 'name' => 'Corporate', 'tenant' => 'globex', 'parent_id' => null],
        ]);

        $this->stub('add_workspace_nested_set')->up();

        foreach (['acme', 'globex'] as $tenant) {
            $this->assertSame(0, AppWorkspace::scoped(['tenant' => $tenant])->getTotalErrors());
        }

        $this->assertSame([1, 2], AppWorkspace::scoped(['tenant' => 'acme'])->whereDescendantOrSelf(1)->orderBy('id')->pluck('id')->all());
    }

    public function testTheWorkspaceNestedSetStubRefusesWorkspacesThatWouldHaveNoTenant(): void
    {
        $this->appWorkspaces();
        DB::table('acl_workspaces')->insert(['name' => 'Branch']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Table [acl_workspaces] already has rows, which would have no tenant.');

        $this->stub('add_workspace_nested_set')->up();
    }

    public function testEnablingTenantsOnAnExistingInstallLetsMembersBeAddedAndResolved(): void
    {
        // Workspaces are off, so the permissions team is the application's own.
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);
        config(['acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);
        $this->stub('add_tenant_column')->up();
        $this->stub('lead_tenant_unique_keys')->up();

        $team = AclTeam::create(['name' => 'Ops', 'tenant' => 'acme']);
        $user = User::factory()->create();
        $team->addUser($user);

        // The users table of this install has no tenant column, so the request's user carries its tenant in memory.
        $user->setAttribute('tenant', 'acme');

        $this->nextRequest($user);
        $this->assertSame(Workspace::HOME, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());
    }

    public function testTheUniqueKeyStubLeadsTheKeysOfAnInstallThatRanTheOldTenantStub(): void
    {
        config(['acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);

        // The state the earlier add_tenant_column left: the column, with the old keys.
        foreach (['roles', 'permissions'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string('tenant')->nullable());
        }

        $this->stub('lead_tenant_unique_keys')->up();
        $this->stub('lead_tenant_unique_keys')->up();
        $this->stub('lead_tenant_unique_keys')->down();

        foreach (['roles' => 'guard_name', 'permissions' => 'guard_name'] as $table => $column) {
            $unique = array_values(array_filter(Schema::getIndexes($table), fn (array $index) => $index['unique'] && ! $index['primary'] && in_array($column, $index['columns'], true)));

            $this->assertCount(1, $unique, $table);
            $this->assertSame('tenant', $unique[0]['columns'][0], $table);
        }

        foreach (['acme', 'globex'] as $tenant) {
            DB::table('roles')->insert(['name' => 'editor', 'guard_name' => 'web', 'tenant' => $tenant, 'team_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertSame(2, DB::table('roles')->where('name', 'editor')->count());
    }

    public function testTheUniqueKeyStubDoesNothingWithTenantsOff(): void
    {
        $this->stub('lead_tenant_unique_keys')->up();

        $this->assertFalse(Schema::hasColumn('roles', 'tenant'));
    }

    public function testTenantsOnWithoutAColumnFailLikeTheFrameworkDoes(): void
    {
        config(['acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => null]);

        try {
            Teams::tenantColumn();
            $this->fail('A missing tenant column was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Error: tenant_foreign_key on config/acl.php not loaded. Run [php artisan config:clear] and try again.', $exception->getMessage());
        }

        config(['acl.column_names.tenant_foreign_key' => '']);

        $this->expectException(RuntimeException::class);
        $this->stub('add_tenant_column')->up();
    }

    public function testTheTenantStubDoesNothingWithTenantsOff(): void
    {
        $this->appTeams();
        config(['acl.tenant' => false]);

        $this->stub('add_tenant_column')->up();

        foreach (['roles', 'app_teams'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'tenant'), $table);
        }
    }
}
