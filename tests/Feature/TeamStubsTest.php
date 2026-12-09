<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\Fixtures\AppTeam;
use Ipsocode\Acl\Tests\Fixtures\AppWorkspace;
use Ipsocode\Acl\Tests\TestCase;
use Ipsocode\Acl\Workspace;
use ReflectionClass;
use RuntimeException;
use Workbench\App\Models\User;

class TeamStubsTest extends TestCase
{
    /**
     * The column names with a tenant column, set whole: the package merges its defaults one level deep.
     */
    protected const array TENANT_COLUMNS = ['teams_inherit_key' => 'inherit_id', 'tenant_foreign_key' => 'tenant'];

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

    /**
     * Get the columns of each unique key of a table, its primary key aside.
     *
     * @return list<list<string>>
     */
    protected function uniqueKeys(string $table): array
    {
        return array_values(array_map(fn (array $index) => $index['columns'], array_filter(Schema::getIndexes($table), fn (array $index) => $index['unique'] && ! $index['primary'])));
    }

    /**
     * Get the columns of a table's primary key.
     *
     * @return list<string>
     */
    protected function primaryKey(string $table): array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary']) {
                return $index['columns'];
            }
        }

        $this->fail("No primary key on {$table}.");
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

    public function testTheTenantStubAddsARequiredColumnToTheTeamTableOnly(): void
    {
        $this->appTeams();

        $this->stub('add_tenant_column')->up();
        $this->stub('add_tenant_column')->up();
        $this->stub('add_tenant_column')->down();

        $this->assertFalse($this->nullable('app_teams', 'tenant'));

        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'tenant'), $table);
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

    #[WithConfig('acl.tenant', true)]
    #[WithConfig('acl.column_names', self::TENANT_COLUMNS)]
    public function testEnablingTenantsOnAnExistingInstallLetsMembersBeAddedAndResolved(): void
    {
        // Workspaces are off, so the permissions team is the application's own.
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(Workspace::HOME);
        $this->stub('add_tenant_column')->up();
        $this->stub('add_tenant_partition')->up();

        $team = AclTeam::create(['name' => 'Ops', 'tenant' => 'acme']);
        $team->syncTeamRoles([]);
        $user = User::factory()->create();
        $team->addUser($user);

        // The users table of this install has no tenant column, so the request's user carries its tenant in memory.
        $user->setAttribute('tenant', 'acme');

        $this->nextRequest($user);
        $this->assertSame(Workspace::HOME, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());
    }

    public function testThePartitionStubGivesThePermissionTablesThePartitionedSchema(): void
    {
        config(['acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);

        $this->stub('add_tenant_partition')->up();
        $this->stub('add_tenant_partition')->up();
        $this->stub('add_tenant_partition')->down();

        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $this->assertFalse($this->nullable($table, 'tenant'), $table);
        }

        $this->assertEqualsCanonicalizing([['tenant', 'team_id', 'name', 'guard_name'], ['tenant', 'id']], $this->uniqueKeys('roles'));
        $this->assertEqualsCanonicalizing([['tenant', 'name', 'guard_name'], ['tenant', 'id']], $this->uniqueKeys('permissions'));
        $this->assertSame(['tenant', 'team_id', 'role_id', 'model_id', 'model_type'], $this->primaryKey('model_has_roles'));
        $this->assertSame(['tenant', 'team_id', 'permission_id', 'model_id', 'model_type'], $this->primaryKey('model_has_permissions'));
        $this->assertSame(['tenant', 'permission_id', 'role_id'], $this->primaryKey('role_has_permissions'));

        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            $this->assertContains(['tenant', 'model_type', 'model_id'], array_column(Schema::getIndexes($table), 'columns'), $table);
        }

        $references = fn (string $table) => array_map(fn (array $key) => [$key['columns'], $key['foreign_table'], $key['foreign_columns']], Schema::getForeignKeys($table));

        $this->assertSame([[['tenant', 'role_id'], 'roles', ['tenant', 'id']]], $references('model_has_roles'));
        $this->assertSame([[['tenant', 'permission_id'], 'permissions', ['tenant', 'id']]], $references('model_has_permissions'));
        $this->assertEqualsCanonicalizing([[['tenant', 'permission_id'], 'permissions', ['tenant', 'id']], [['tenant', 'role_id'], 'roles', ['tenant', 'id']]], $references('role_has_permissions'));

        // Two tenants may hold a role of the same name, and an assignment cannot reach into another tenant.
        $acme = DB::table('roles')->insertGetId(['tenant' => 'acme', 'name' => 'editor', 'guard_name' => 'web']);
        DB::table('roles')->insert(['tenant' => 'globex', 'name' => 'editor', 'guard_name' => 'web']);

        $this->expectException(QueryException::class);
        DB::table('model_has_roles')->insert(['tenant' => 'globex', 'team_id' => 0, 'role_id' => $acme, 'model_type' => 'user', 'model_id' => 1]);
    }

    public function testThePartitionStubGivesTheAssignmentsOfAnEarlierInstallTheirRolesTenant(): void
    {
        config(['acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);

        // SQLite rebuilds a populated table only outside a transaction, as the migration runs, so there the
        // install is a database of its own rather than the test's, which a transaction wraps.
        $default = config()->string('database.default');
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $file = ParallelTesting::tempDir('acl-upgrade.sqlite');

        if ($sqlite) {
            touch($file);
            config(['database.connections.upgrade' => [...config()->array("database.connections.{$default}"), 'database' => $file], 'database.default' => 'upgrade']);
        }

        try {
            if ($sqlite) {
                (require dirname((string) (new ReflectionClass(PermissionRegistrar::class))->getFileName()) . '/../database/migrations/2025_07_02_000000_create_permission_tables.php')->up();
            }

            // The state an earlier add_tenant_column left: a nullable column, stamped on roles and permissions only.
            foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string('tenant')->nullable());
            }

            $role = DB::table('roles')->insertGetId(['tenant' => 'acme', 'name' => 'editor', 'guard_name' => 'web']);
            $permission = DB::table('permissions')->insertGetId(['tenant' => 'acme', 'name' => 'posts.edit', 'guard_name' => 'web']);
            DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
            DB::table('model_has_roles')->insert(['team_id' => 0, 'role_id' => $role, 'model_type' => 'user', 'model_id' => 1]);
            DB::table('model_has_permissions')->insert(['team_id' => 0, 'permission_id' => $permission, 'model_type' => 'user', 'model_id' => 1]);

            $this->stub('add_tenant_partition')->up();

            foreach (['role_has_permissions', 'model_has_roles', 'model_has_permissions'] as $table) {
                $this->assertSame(['acme'], DB::table($table)->pluck('tenant')->all(), $table);
                $this->assertSame('tenant', $this->primaryKey($table)[0], $table);
            }

            $this->assertFalse($this->nullable('roles', 'tenant'));
        } finally {
            if ($sqlite) {
                DB::purge('upgrade');
                config(['database.default' => $default]);
                unlink($file);
            }
        }
    }

    public function testThePartitionStubRefusesARoleWithoutATenant(): void
    {
        config(['acl.tenant' => true, 'acl.column_names.tenant_foreign_key' => 'tenant']);
        Schema::table('roles', fn (Blueprint $blueprint) => $blueprint->string('tenant')->nullable());
        DB::table('roles')->insert(['name' => 'editor', 'guard_name' => 'web']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Table [roles] has rows with no tenant in [tenant].');

        $this->stub('add_tenant_partition')->up();
    }

    public function testThePartitionStubDoesNothingWithTenantsOff(): void
    {
        $this->stub('add_tenant_partition')->up();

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
