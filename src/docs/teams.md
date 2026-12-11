# Teams

| Concept | Built on |
|---|---|
| Tenant (`acl.tenant`) | The framework's row partition: every permission table carries the tenant column. Off, there is one tenant and no partition |
| Workspace (`acl.workspace`) | The framework's team: a tree of workspaces, one root per tenant, stored as a nested set |
| Team | A model of the package that owns one role. That role's permissions are those of the roles the team holds and inherits |
| Org role | One `model_has_roles` row: the team's role, the user, and the workspace as the team key |

A team is an organizational role: one set of the global roles, held by every member of the team. A member holds the team's role (see [Team Roles](#team-roles)), once, in the workspace the org role is held in, which the framework calls the team of the assignment; with workspaces off, that is the home workspace. The roles a team holds itself are rows of the `acl_team_role` table, one per team and role, which the team, its roles and its `inherit_id` change through `syncTeamRoles()` and which are removed with the team or the role. Checks see the permissions of the team's role through the org role that covers the request. They never see the roles the team holds: `hasRole('editor')` is false for a member, while `can()` and `hasPermissionTo()` answer as they did.

```php
$ops = AclTeam::create(['name' => 'Ops']);

$ops->syncTeamRoles(['editor']);
$ops->addUser($user); // the user holds Ops's role: the permissions of editor

$ops->removeUser($user);
```

Use `Ipsocode\Acl\Models\AclTeam`, or add `IsTeam` to your own model (and implement `Ipsocode\Acl\Contracts\Team`). A team needs no roles to have members: a member of a team without roles is in the team and holds nothing. The first call of `addUser()` writes the team's role when the team has none.

## Changing a Team

A change to a team's roles, or to its inherited team, rewrites the role of that team and of every team that inherits it. It writes no row for a member, so a member's next permission check reflects it, in a request and in a job that no request preceded, and the cost does not grow with the members. Adding, moving or removing an org role writes only that user's assignment and invalidates that user's cached assignments and nothing else. A role or a direct permission you give a user with `assignRole()` or `givePermissionTo()` is never overwritten by the package.

## Tenants

Set `acl.tenant` to `true` to keep each tenant's roles, permissions and teams apart. The package registers its tenant as the framework's [row partition](https://github.com/hypervel/components/blob/0.4/src/docs/permission.md#row-partitioning), so the framework scopes every role and permission query to the current tenant, stamps the tenant on each row and assignment, and keys its permission cache by tenant. Two tenants may each have a role of the same name, and a role change in one tenant leaves another's cached catalog alone. With `acl.tenant` off, no partition is configured, and an application stays free to configure one of its own.

The setup command adds the `add_tenant_partition` migration, which recreates the five permission tables in the partitioned shape the framework documents: the tenant column, named by `acl.column_names.tenant_foreign_key`, leads every key, and the assignment tables reference the role or permission of their own tenant. Because it recreates the tables, it fails while one of them has rows, which would have no tenant, so enable `acl.tenant` before anything is seeded. For a team model of your own, the setup command also adds a migration that puts the tenant column on its table. The package's own team and workspace tables get it from their migrations.

An install that used the earlier tenant column on the permission tables, and pointed `permission.models.role` and `permission.models.permission` at the package's `Ipsocode\Acl\Models\Role` and `Ipsocode\Acl\Models\Permission`, no longer needs them: remove them from the configuration so the framework's own models are used, since those two classes are gone, as are the registrar the package bound and the `add_tenant_column` and `lead_tenant_unique_keys` migrations for the permission tables. Move its rows into the partitioned tables, or delete them, before running `add_tenant_partition`. The package's team and workspace models keep the `BelongsToTenant` trait, which your own team or workspace models may use too.

The current tenant lives in `Ipsocode\Acl\Tenant`, for the current request or job only:

```php
Tenant::run('acme', function () {
    Role::create(['name' => 'auditor']); // belongs to acme
});
```

The teams and workspaces see the current tenant's rows only, and new ones are stamped with the current tenant. No row is shared between tenants: creating a team or workspace with no tenant, given or current, throws a `LogicException`. Reaching a role or permission with no tenant, creating one or only querying, throws the framework's `PermissionPartitionNotResolved`, and so does seeding outside a tenant, so seed each tenant's catalog in its own tenant. `addUser()` and `removeUser()` run in the team's own tenant, whichever one the caller acts in.

Add the `HasTenant` trait to your user model, and `ResolveAcl` sets the user's tenant on each request. By default it reads the user's `acl.column_names.tenant_foreign_key` column; override `tenantKey()` to take the tenant from somewhere else.

A person who works for several tenants holds an org role in each and needs only one account. `ResolveAcl` asks the `TenantResolver` in which tenant the request acts: the `X-Tenant` header or a `tenant` route parameter, which is kept in the session as the selection; else the selection; else the user's `tenantKey()`; else the only tenant in which the user holds an org role. Send an empty `X-Tenant` header to forget the selection. A tenant in which the user holds no org role is refused with 403 and leaves the selection as it was, and a selection that no longer holds is forgotten. Switching tenant forgets the workspace selection, so the request acts in the new tenant's default workspace. `Teams::tenantsOf($user)` returns the tenants in which a user holds org roles, for a page that offers a switcher. Bind your own `Ipsocode\Acl\Contracts\TenantResolver` to read the tenant from elsewhere.

A user row that carries that column with a value belongs to that tenant only: the framework refuses it an org role in any other tenant. A user who works in several tenants has no value in the column, and keeps a home tenant in a column of another name that the model's `tenantKey()` reads. With `acl.tenant` on, a request never runs unscoped: `ResolveAcl` throws a `LogicException` for a signed-in user whose model does not use `HasTenant`, and refuses a user with no tenant at all with 403.

Nothing sets the tenant for you outside a request. A queued job or a code path that runs on its own has to wrap its work in `Tenant::run()`, and a console command takes the tenant from its `--tenant` option (see [The current team](#the-current-team)). Creating a team or workspace with no tenant throws a `LogicException` that says so.

A user is in one team per tenant. With `acl.tenant` off, all teams are one tenant. `addUser()` throws `UserAlreadyInTeam` for a second team in the tenant. Remove the user from the first team to move them.

## Inheritance

A team holds the roles of the team named by its `inherit_id`, which is a row of the same table, and of that team's own inherited team, and so on. Cycles are cut. Changing a team's roles or its `inherit_id` rewrites that team's role and those of every team that inherits it, as above. Checks never walk the chain. The rewrite reads it from a cached list of each team's inherited team keys, and reaches the teams below through a cached list of their keys. Both are kept right as teams are created, moved and deleted through the model. A raw query that changes `inherit_id` skips this, so call `TeamChains::forgetChains()` for the moved team and `TeamChains::forgetDependentsAbove()` with its old and new inherited team's keys.

## The current team

`ResolveAcl` sets the current tenant and the permissions team for a request, and writes nothing. A signed-in user must be in exactly one team of their tenant, else the request is refused with 403. The permissions team is the workspace the covering org role is held in: the home workspace with workspaces off. Every console command accepts `--tenant=<id>` and `--workspace=<key>`, which select the tenant and the workspace the command runs in, and the workspace is also the permissions team. `--workspace` also selects its workspace's own tenant when workspaces have a model, so `--workspace` alone is enough for a command to run in the right tenant. When both are given and the workspace belongs to another tenant, the command fails with an `InvalidArgumentException` before it runs. A command run with neither option has no tenant, and with `acl.tenant` on it throws a `LogicException` where it needs one.

```bash
php artisan db:seed --class=AclSeeder --tenant=acme
php artisan db:seed --class=AclSeeder --workspace=7
```

## Team Roles

Each team also owns a role of its own, kept by the package: one per guard that one of the team's effective roles belongs to, and always one for the first guard of `acl.guards`, named `acl-team:` and the team's key. The name never comes from the team's display name, so renaming a team writes no role. The role has no permissions team and belongs to the team's tenant. Its permissions are those of every role the team holds and of every role held by a team in its inheritance chain, and a permission any of them denies is denied on it.

The package rewrites the role whenever the team's roles or inherited team change, whenever a team above it changes, whenever the permissions of a role the team holds or inherits are attached or detached, and whenever such a role is deleted. It writes the role with the framework's own `syncPermissionEffects()`, so the framework invalidates its own cache, and it never touches a member. A team that loses all its roles keeps its role, empty. Deleting a team deletes its roles, which takes them from its members. A member holds the role through `addUser()`, one assignment per guard, whose team key is the workspace.

Do not edit a team role. `GET acl/roles` and the role routes leave team roles out, and the seeder never prunes them. The rewrite listens to the framework's `PermissionAttachedEvent` and `PermissionDetachedEvent`, so keep `permission.events_enabled` on.
