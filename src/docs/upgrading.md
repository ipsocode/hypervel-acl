# Upgrading

- [Upgrade Notes](#upgrade-notes)
- [Rebuilding a Development Database](#rebuilding-a-development-database)

<a name="upgrade-notes"></a>
## Upgrade Notes

Only `v0.0.1` has been tagged and the package is for development only, so the changes since it come with no data migration. The migrations and stubs were rewritten in place.

- **A member holds no copy of a team's roles.** An org role is one assignment of the team's role in `model_has_roles`, with the workspace as its team key. Changing a team's roles or its inherited team writes no member row.
- **Tenants use the framework's row partition,** with the tenant column on the five permission tables, in place of a column, scope and registrar of the package's own. A user's tenant is read from the user model through `HasTenant`, and a user may hold org roles in several tenants.
- **Workspaces are the framework's team.** With workspaces on, set `permission.teams` to `true` and `permission.models.team` to the workspace model. With them off, the package needs neither. The home workspace is the root row of a tenant's tree.
- **`GET reach` answers what the signed-in user can switch between,** and `GET teams/{id}/users` lists one entry per org role with its workspace. `PATCH teams/{id}/users/{user}` moves an org role and needs `acl.teams.users.update`.
- **New:** `moveUser()` and `Teams::moveWorkspace()`, and the `InWorkspaces` trait, which attaches your own models to workspaces.

<a name="rebuilding-a-development-database"></a>
## Rebuilding a Development Database

Reset the database and migrate it again, then seed it:

```sh
php artisan migrate:fresh --seed
```

Do this after the settings of your install change, since the tables are shaped by them. `php artisan acl:status` lists what the settings need and whether each migration has run.
