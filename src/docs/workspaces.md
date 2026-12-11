# Workspaces

| Concept | Built on |
|---|---|
| Tenant (`acl.tenant`) | The framework's row partition: every permission table carries the tenant column. Off, there is one tenant and no partition |
| Workspace (`acl.workspace`) | The framework's team: a tree of workspaces, one root per tenant, stored as a nested set |
| Team | A model of the package that owns one role. That role's permissions are those of the roles the team holds and inherits |
| Org role | One `model_has_roles` row: the team's role, the user, and the workspace as the team key |

- [Introduction](#introduction)
- [Configuration](#configuration)
- [The Home Workspace and Globals Team](#the-home-workspace-and-globals-team)
- [Org Roles](#org-roles)
- [The Current Workspace](#the-current-workspace)
- [Seeding Roles](#seeding-roles)
- [Models in Workspaces](#models-in-workspaces)
- [Caching](#caching)
- [Workspaces in the API](#workspaces-in-the-api)

<a name="introduction"></a>
## Introduction

Workspaces let a team's roles apply in a part of your organization, such as a region or a branch. Each workspace is the framework's [team](https://hypervel.org/docs/permission#teams): the same user can hold different org roles in each one. A user holds an org role, a team in a workspace, and may hold several as long as their workspaces do not reference each other.

Workspaces are optional. With `acl.workspace` off, nothing described here exists.

<a name="configuration"></a>
## Configuration

Set `acl.workspace` to `true`, which needs teams: set `permission.teams` to `true` and `permission.models.team` to the workspace model (`Ipsocode\Acl\Models\AclWorkspace`, or your own), or to `null` for flat workspaces. The team column of `model_has_roles`, `permission.column_names.team_foreign_key`, then holds a workspace's key. `acl.models.team` is the package's own team model, `Ipsocode\Acl\Models\AclTeam`, unless you name yours.

Workspaces are flat by default: your application identifies them itself, and an org role applies only in its own workspace. To arrange them as a tree, set `acl.models.workspace` to `Ipsocode\Acl\Models\AclWorkspace`, or to your own model, which must use the `Hypervel\NestedSet\HasNode` trait. An org role then also applies in every workspace beneath its own.

An org role is one assignment of the team's role in `model_has_roles`, with the workspace as its team key. With workspaces off, every org role is held in the home workspace, and a user holds one.

<a name="the-workspace-tree"></a>
## The Workspace Tree

The tree is a [nested set](https://hypervel.org/docs/nested-set): every workspace carries `_lft`, `_rgt`, `depth` and `parent_id` columns, so the workspaces above or beneath one are found with a single indexed comparison, and the package keeps no cache of the tree. With `acl.tenant` on, each tenant has a tree of its own, and a workspace cannot be moved beneath another tenant's.

Change workspaces through the model, as the nested set requires: a raw query that moves or deletes a row leaves the tree broken. The package serializes every create, move and delete of a tenant's tree with a cache lock and runs it in one transaction. `php artisan acl:status` reports a tree that has errors, and `AclWorkspace::fixTree()` repairs it.

If you use your own workspace model, add `HasNode` to it and name the tenant column in `getScopeAttributes()` when tenants are on. Publish the `add_workspace_nested_set` migration with `acl:setup`: it adds the missing columns and indexes and computes the bounds of every tenant's tree from the parents already stored.

<a name="the-home-workspace-and-globals-team"></a>
## The Home Workspace and Globals Team

With a workspace model, the root of a tenant's tree is the home workspace: a row like any other, which you can list, rename and attach models to, and the default when none is set. An org role held there covers every workspace of the tenant. The root is the one workspace without a parent. It is created the first time a tenant gets a workspace or an org role, and `Workspaces::root()` returns it. Creating a second workspace without a parent, moving the root and deleting the root are refused, and `acl:status` reports a tenant whose tree has more or fewer than one root.

With flat workspaces, or with workspaces off, the default workspace is `0`, which an org role covers every workspace from.

Each tenant has a `Globals` team, created the first time a team is. With workspaces on, a team that inherits no other team inherits `Globals`, so the roles you give it are held by everyone in the tenant. Use `Teams::globals()` to get it.

<a name="org-roles"></a>
## Org Roles

```php
$ops->addUser($user, $north->id);

$ops->removeUser($user, $north->id);
$ops->removeUser($user, [$north->id, $south->id]);
```

`removeUser` takes a workspace key, a list of them, or none for every org role the team holds. It removes those assignments in one transaction.

A user may hold several org roles, in any teams, but not in workspaces that reference each other: the same workspace, one above or beneath the other, or the home workspace together with any other. Before the org role is written, the `OrgRoleAdding` event is dispatched and the package refuses a conflict with a `UserAlreadyInTeam` exception. Adding the same team in the same workspace again changes nothing.

To change the workspace a user holds a team in, move the org role. The user keeps it throughout: it is removed and assigned again in one transaction, which locks the user's row as `addUser` does and fails, leaving the old org role in place, when the new one is refused.

```php
$ops->moveUser($user, $north->id, $south->id);
```

`moveUser` throws a `UserNotInTeam` exception when the user does not hold the team in the first workspace. The `OrgRoleAdding` event is dispatched for the new workspace with the old one in its `from` property, which the package leaves out of its comparison, so an org role may move to a workspace above or beneath the one it leaves.

To move everyone at once, for example when a workspace closes, use `Teams::moveWorkspace()`. It moves every org role held in one workspace of the current tenant to another and returns how many moved, in a fixed number of queries however many there are. A user who already holds the team in the target keeps that one. If a moved user holds another org role that references the target, the move throws `UserAlreadyInTeam` and nothing moves.

```php
Teams::moveWorkspace($north->id, $south->id);
```

Both invalidate only the cached assignments of the users they move.

Moving a workspace changes which workspaces an org role covers, and writes nothing. Deleting one removes the org roles and other assignments held in it, and the roles that belong to it alone.

<a name="the-current-workspace"></a>
## The Current Workspace

The `ResolveAcl` middleware sets the workspace first, then acts with the org role that covers it, setting the permissions team to the workspace that org role is held in. It uses the workspace the request names in the `X-Workspace` header or a `workspace` route parameter, which is kept in the session as the user's selection; else the selection; else the workspace of the user's only org role; else the home workspace. A workspace none of the user's org roles covers is refused with a 403, and a stale selection is forgotten when that happens. Bind your own `Ipsocode\Acl\Contracts\WorkspaceResolver` to read it from elsewhere.

Outside a request, use `Workspace::run($id, fn () => ...)` and set the permissions team, or pass `--workspace` to an Artisan command, which sets both.

<a name="seeding-roles"></a>
## Seeding Roles

Roles and permissions are seeded once, whatever the number of workspaces: every team may hold them.

<a name="models-in-workspaces"></a>
## Models in Workspaces

To limit what a user sees to the workspace they act in, put your own models in workspaces. Add the `InWorkspaces` trait to a model, and attach it to as many workspaces as it belongs to, in different branches of the tree:

```php
use Ipsocode\Acl\Concerns\InWorkspaces;

class Store extends Model
{
    use InWorkspaces;
}

$store->attachToWorkspace($north);
$store->detachFromWorkspace($north);
$store->syncWorkspaces([$north, $south]);

$store->workspaces; // The workspaces it is attached to.
```

A model is in the workspaces it is attached to and in every workspace above them, so a region sees the models of each of its branches, and a model attached to a region is not in its branches. Attaching a workspace of another tenant fails with a `ModelNotFoundException`. The trait needs the package's workspace model, or one of your own that uses `HasNode`: with flat workspaces, it throws a `LogicException` that names `acl.models.workspace`.

Query the models of a workspace with the `inWorkspace` scope, or of the one the request acts in with `inCurrentWorkspace`:

```php
Store::query()->inWorkspace($north)->get();

Store::query()->inCurrentWorkspace()->get();
```

The scopes add one subquery to your query and nothing else. The trait adds no global scope, so a command or job that acts in no workspace never sees nothing or everything without asking for it.

Authorize with the permission and the scope together, so a user sees what they may and only where they act:

```php
public function viewAny(User $user): bool
{
    return $user->can('stores.view');
}

public function index(): Collection
{
    return Store::query()->inCurrentWorkspace()->get();
}
```

Deleting a workspace deletes the rows that attach models to it, and so does deleting a model. A soft-deleted model keeps its workspaces until it is force deleted. Attaching and detaching leave the permission cache alone.

The workspaces migration creates the `acl_workspace_models` table, with the same key type as the workspaces. Run it again where the workspaces table already exists.

<a name="caching"></a>
## Caching

The package keeps no cache of its own for the workspace tree: the tree is read from its bounds, so the permission cache is the only one. A change touches as little of it as it can. It never flushes the permission cache, so an org role change invalidates the assignments of the user it concerns and no other user's:

| Change | Other users' assignments | Catalog entry | Assignment token |
|---|---|---|---|
| `addUser`, `removeUser`, `moveUser`, `moveWorkspace` | kept | kept | unchanged |
| Moving, renaming or deleting a workspace | kept | kept | unchanged |
| Renaming a team | kept | kept | unchanged |
| `syncTeamRoles`, changing a team's inherited team, changing the permissions of a role a team holds | kept | replaced | unchanged |
| Deleting a team | discarded | replaced | rotated |

Deleting a team deletes its role, and the framework rotates a tenant's assignment token when a role is deleted, so every user of the tenant has their assignments read again on the next check. Deleting a workspace removes the org roles held in it and beneath it, and the next check of each of those users fails there.

<a name="workspaces-in-the-api"></a>
## Workspaces in the API

When the [management API](api.md) is enabled, with a workspace model, `acl/workspaces` (index, store, show, update, destroy) are available, and `GET acl/reach` lists [what the user can switch between](api.md#the-reach-of-a-user). Adding a user to a team takes an optional `workspace`, and removing one takes an optional `?workspace=`. They are limited to the workspace the request acts in and beneath it: a user is added to the one the request acts in when none is given, and removed from every org role of the team within the reach when none is given, and the team's members listed are those within it. Only the home workspace may place a workspace at the top of the tree. A move is rejected when it would put a workspace beneath itself, or leave a user with org roles in workspaces that reference each other. Deleting a workspace that has others beneath it returns a 409.

The workspace endpoints read and write the `name`, `kind` and `meta` columns, so a workspace model of your own needs them to use the API.

The `meta` column on teams and workspaces holds free-form data for your application. It is stored as `text` and cast to an array, and the package never queries inside it, so filter on a column of your own if you need to.
