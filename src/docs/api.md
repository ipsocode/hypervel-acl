# The management API

Set `acl.routes.enabled` to mount the role, permission and team controllers. Each route requires the permission named after it (`acl.roles.update`), set in `acl.routes.permissions`.

| Route | Does |
|---|---|
| `roles`, `permissions` | CRUD; `PUT roles/{id}/permissions` syncs allowed and denied permissions |
| `GET/POST teams`, `GET/PUT/DELETE teams/{id}` | CRUD, limited to the current team's tenant; deleting a team that other teams inherit returns a 409 |
| `PUT teams/{id}/roles` | Replace the team's roles; the team's own role is rewritten, and no member row changes |
| `GET/POST teams/{id}/users`, `DELETE teams/{id}/users/{user}` | List, add and remove members; 422 when the user is in another team of the tenant |
| `PATCH teams/{id}/users/{user}` | With workspaces on, move a member's org role: see [Members](#members) |
| `GET reach` | What the signed-in user can switch between: see [The Reach of a User](#the-reach-of-a-user) |

Roles made through the API are global.

<a name="members"></a>
## Members

`GET teams/{id}/users` lists one entry per org role of the team within the reach of the request: the user's key and the workspace the team is held in, which is `null` with workspaces off. A user who holds the team in two workspaces appears twice.

```json
{ "data": [{ "user": 5, "workspace": { "id": 7, "name": "North", "kind": "region" } }] }
```

`PATCH teams/{id}/users/{user}` moves an org role, with the `from` and `to` workspace keys. It needs the `acl.teams.users.update` permission, which `acl.routes.permissions` can rename like the others, and it answers with the entry in `to`. It answers 422 when the user does not hold the team in `from`, or when either workspace is outside the reach of the request, and 409 when `to` references another org role of the user.

<a name="the-reach-of-a-user"></a>
## The Reach of a User

`GET reach` tells a page what the signed-in user may switch between, so it can offer a tenant or workspace switcher without asking for each in turn. It answers in a fixed number of queries, however large the tree is:

```json
{
  "data": {
    "tenants": ["acme", "globex"],
    "org_roles": [
      { "team": { "id": 3, "name": "Ops" }, "workspace": { "id": 7, "name": "North", "kind": "region" } }
    ],
    "workspaces": [
      { "id": 7, "name": "North", "kind": "region", "parent_id": 1, "depth": 1, "org_role_workspace_id": 7 },
      { "id": 9, "name": "Branch", "kind": "branch", "parent_id": 7, "depth": 2, "org_role_workspace_id": 7 }
    ],
    "current": { "tenant": "acme", "workspace": 7, "team": 3 },
    "switch": { "tenant": true, "workspace": true }
  }
}
```

- `tenants` holds the tenants the user holds an org role in. It is left out when `acl.tenant` is off.
- `org_roles` holds the org roles of the current tenant. With `acl.workspace` off, their `workspace` is `null`.
- `workspaces` holds every workspace the org roles cover, in tree order, each with the workspace of the org role that covers it. With flat workspaces, it holds the org roles' workspace keys only, and with workspaces off it is empty.
- `current` is where the request acts: the tenant, the workspace, and the team of the org role that covers it.
- `switch` says whether there is more than one tenant or workspace to choose from.

To list the workspaces beneath the one the request acts in, use `GET workspaces`.

To manage roles, teams and workspaces from a browser, enable [the management UI](ui.md); it carries its own copy of these routes, so this API can stay off.
