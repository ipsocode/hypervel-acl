# Installation

Require the package and publish the config:

```sh
composer require ipsocode/hypervel-acl
php artisan vendor:publish --tag=acl-config
```

The package builds on the framework's permission tables instead of replacing them. In `config/permission.php`, set `events_enabled` to `true` (the package rewrites teams' roles from the permission events). Workspaces hold an org role as the permission team key, so with `acl.workspace` on, also set `teams` to `true` and name the workspace model in `models.team`; without workspaces the package needs neither, and leaves the permissions team to your application (none when teams are off, your own when you use the framework's teams yourself); a team model of your own goes in `acl.models.team`. Then run the setup command:

```sh
php artisan acl:setup
```

It publishes the framework's permission migration if your application has none.

When `acl.models.team` is unset (it defaults to the package's own), the package uses its own `Ipsocode\Acl\Models\AclTeam` and loads the migrations that create its `acl_teams` table and the `acl_team_role` table of the roles each team holds itself; publish them with the `acl-migrations` tag to customize them. For a team model of your own, the setup command adds a migration that gives its table the inheritance column (`acl.column_names.teams_inherit_key`) and one that creates the `acl_team_role` table, referencing your team table. With `acl.tenant` set to `true`, it also adds `add_tenant_partition`, which recreates the five permission tables in the framework's partitioned shape, led by the tenant column (`acl.column_names.tenant_foreign_key`), and one that puts the column on your team table, wherever it is missing.

<a name="choosing-an-install"></a>
## Choosing an Install

Each install below lists the settings it needs and nothing else. Run `php artisan acl:setup`, then `php artisan migrate`, once they are in place.

### One Tenant, No Workspaces

Every user holds one team, once, and the permissions team stays the application's own.

```php
// config/permission.php
'events_enabled' => true,
'teams' => false,

// config/acl.php
'workspace' => false,
'tenant' => false,
```

### Workspaces

A user holds a team in a workspace, which the framework calls the team of an assignment. The workspaces form a tree, with one root per tenant.

```php
// config/permission.php
'events_enabled' => true,
'teams' => true,
'models' => [
    'team' => Ipsocode\Acl\Models\AclWorkspace::class,
],

// config/acl.php
'workspace' => true,
'tenant' => false,
'models' => [
    'workspace' => Ipsocode\Acl\Models\AclWorkspace::class,
],
```

If the permission tables already exist without team columns, run `php artisan permission:setup-teams` before you migrate. For flat workspaces, which your application identifies itself, set `permission.models.team` and `acl.models.workspace` to `null`.

### Tenants

Each tenant has its own roles, permissions, teams and workspaces, kept apart by the framework's row partition. The user model uses `Ipsocode\Acl\Concerns\HasTenant`.

```php
// config/permission.php
'events_enabled' => true,
'teams' => false,

// config/acl.php
'tenant' => true,
'workspace' => false,
'column_names' => [
    'teams_inherit_key' => 'inherit_id',
    'tenant_foreign_key' => 'tenant',
],
```

`acl:setup` then adds the `add_tenant_partition` migration, which recreates the five permission tables in the partitioned shape. Tenants and workspaces combine: set `permission.teams` and `acl.workspace` as under Workspaces as well.

### Command Options

Every `acl:*` command first checks that the framework's permission package is active, and stops with a message naming the missing step when it is not:

- The permission service provider is not loaded: do not exclude `hypervel/permission` from package discovery, or register `Hypervel\Permission\PermissionServiceProvider`.
- The permission config has no table names: run `php artisan vendor:publish --tag=permission-config`.
- The permission package has teams off, which workspaces need: set `permission.teams` to `true`, then run `php artisan permission:setup-teams` if the permission tables already exist.
- The permission tables are not migrated: run `php artisan acl:setup`, then `php artisan migrate`. `acl:setup` itself skips this check, since it publishes the migration.

`acl:setup` takes two options. `--pretend` lists the migrations it would write and writes nothing, not even the bundled UI's assets. `--force` overwrites the migrations a previous run generated, in place, and does not ask for confirmation. Without either, the command asks before it writes; under `--no-interaction` it never asks and proceeds.

```sh
php artisan acl:setup --pretend
php artisan acl:setup --force
```

An interactive `acl:*` command also offers to take the missing step itself. When `config/permission.php` is not published, it offers to publish it (`vendor:publish --tag=permission-config`); when workspaces are on and teams are off, it offers to set `'teams' => true` in that file, and tells you to set it yourself when the file does not hold `'teams' => false,` exactly once. Run the command again once it has published or changed the config, since the config is read at boot; it says nothing of the kind when you decline. When the permission tables are not migrated, it offers to run `acl:setup`, which publishes the permission migration with the package's own; run `php artisan migrate` and then the command again. When that migration is already published and only `migrate` is pending, it says so and makes no offer; when `acl:setup` publishes nothing, it prints no migrate hint. Under `--no-interaction` or `--pretend` it never asks, and only prints the message.

`acl:status` prints the permission package state, which of teams, tenant and workspace are on, the team and workspace models, the guards, the users table, the key type of the package's tables, and whether each migration the setup generates is published or pending. It exits non-zero, with the reason printed, when the permission package is not active, `acl.tenant` is on without a tenant column, the users table is missing or its key type differs from the user model's, `acl.key_type` differs from the permissions table's key type, or it differs from the key type the role model generates, so CI can use it:

```sh
php artisan acl:status
```

`--only` limits the report to a feature, `tenant` or `workspace`, and may be given more than once. A limited report keeps the permission package line and its problem, and otherwise shows only the settings, migrations and problems of the features it names, so a CI step can check one feature alone. It still reports a key type that disagrees with the permissions table and a missing or mismatched users table, and fails on them, since every feature's migrations build on those tables. The option is not called `--workspace`, which every command already takes to name the workspace it runs in:

```sh
php artisan acl:status --only=tenant
php artisan acl:status --only=tenant --only=workspace
```

`acl:make-seeder` takes the seeder's name (`AclSeeder` by default) and `--force`, which replaces a seeder that already exists.

If workspaces are on and the permission tables already exist without team columns, set `permission.teams` to `true` and run the framework's `permission:setup-teams` first. Run `php artisan migrate` afterwards.

## UUID and ULID Keys

The package's tables use the key type of the framework's permission tables, so an application whose roles and permissions use UUIDs or ULIDs needs no setup beyond [the framework's own](https://github.com/hypervel/components/blob/0.4/src/docs/permission.md#uuid-and-ulid-keys). `acl.key_type` is `null` by default: the `acl_teams`, `acl_team_role` and workspace migrations copy the type of the permissions table's `id` column when the table exists, and otherwise the type of the key the configured `permission.models.role` generates (`HasUuids` or `HasUlids`), or, when that model names none, the type the first `acl.guards` guard's user model generates. Set it to `id`, `uuid` or `ulid` to choose the type yourself, before you run the migrations. When `acl.key_type` is `null` and the permission tables are not migrated yet, an interactive `acl:setup` asks which type to use and sets the answer as `key_type` in your `config/acl.php` (publishing it first if needed); it never asks under `--no-interaction` or `--pretend`. The framework's role and permission models do not follow `acl.key_type`: an application whose roles and permissions use UUIDs or ULIDs adds `HasUuids` or `HasUlids` to its own role and permission models, which extend the framework's, and names them in `permission.models`. `acl:status` fails when `acl.key_type` differs from the key type the configured role model generates.

Every model that receives assignments must use the same key type as the morph key columns of the permission tables (`permission.column_names.model_morph_key`). A team model of your own keeps its own key type, and the setup command's migrations match it.
