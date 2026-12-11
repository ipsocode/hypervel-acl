<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Access;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Permission\Guard;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Support\Config as AclConfig;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;
use stdClass;

/**
 * The org roles: the assignments of team roles to users, one `model_has_roles` row per guard of
 * the team's role, whose team key is the workspace the org role is held in.
 */
class OrgRoles
{
    public function __construct(protected PermissionRegistrar $registrar, protected Reach $reach)
    {
    }

    /**
     * Start a query on the org roles of a tenant, or of the only one with tenants off.
     */
    public function rows(int|string|null $tenant): QueryBuilder
    {
        $column = Teams::tenantColumn();

        return DB::table(Config::modelHasRolesTable())
            ->join(Config::rolesTable(), Config::rolesTable() . '.id', '=', Config::modelHasRolesTable() . '.' . $this->registrar->pivotRole)
            ->where($this->roleName(), 'like', Teams::ROLE_PREFIX . '%')
            ->when($column !== null, fn (QueryBuilder $query) => $query->where(Config::rolesTable() . '.' . $column, $tenant));
    }

    /**
     * Start a query on the org roles of a team.
     *
     * @param Model&Team $team
     */
    public function forTeam(Team $team): QueryBuilder
    {
        return $this->rows($team->tenant())->where($this->roleName(), Teams::roleName($team));
    }

    /**
     * Start a query on the org roles a user holds in a tenant.
     */
    public function forUser(Model $user, int|string|null $tenant): QueryBuilder
    {
        return $this->rows($tenant)
            ->where(Config::modelHasRolesTable() . '.model_type', $user->getMorphClass())
            ->where($this->userColumn(), $user->getKey());
    }

    /**
     * Get the tenants in which a user holds org roles, whichever tenant is current.
     *
     * @return list<int|string>
     */
    public function tenantsOf(Model $user): array
    {
        $column = Config::rolesTable() . '.' . Teams::tenantColumn();

        /** @var list<int|string> */
        return DB::table(Config::modelHasRolesTable())
            ->join(Config::rolesTable(), Config::rolesTable() . '.id', '=', Config::modelHasRolesTable() . '.' . $this->registrar->pivotRole)
            ->where($this->roleName(), 'like', Teams::ROLE_PREFIX . '%')
            ->where(Config::modelHasRolesTable() . '.model_type', $user->getMorphClass())
            ->where($this->userColumn(), $user->getKey())
            ->distinct()
            ->pluck($column)
            ->all();
    }

    /**
     * Get the org role of a user held in the workspace or above it, with the key of its team and the workspace it is held in.
     *
     * The tree answers it in one query, from the bounds. The org roles of a user never reference each
     * other, so at most one covers a workspace.
     */
    public function covering(Model $user, int|string|null $tenant, int|string $workspace): ?stdClass
    {
        $query = $this->forUser($user, $tenant);

        $this->reach->whereCovering($query, $this->workspaceColumn(), $workspace);

        /** @var null|stdClass $row */
        $row = $query->first([$this->roleName() . ' as team', $this->workspaceColumn() . ' as workspace']);

        return $row === null ? null : (object) ['team' => $this->teamKey($row->team), 'workspace' => $row->workspace];
    }

    /**
     * Move every org role held in one workspace of a tenant to another, and return how many moved.
     *
     * A fixed number of queries whatever the count: one refuses the move when a moved user holds another org
     * role the target would clash with, then the org roles the user already holds in the target are deleted
     * and the rest are moved. Only each moved user's cached assignments are invalidated, under both workspaces.
     *
     * @throws UserAlreadyInTeam
     */
    public function moveWorkspace(int|string|null $tenant, int|string $from, int|string $to): int
    {
        $table = Config::modelHasRolesTable();
        $workspace = $this->workspaceColumn();
        $role = $table . '.' . $this->registrar->pivotRole;
        $morph = $table . '.model_type';
        $user = $this->userColumn();
        $tenantColumn = Teams::tenantColumn();

        return DB::transaction(function () use ($tenant, $from, $to, $table, $workspace, $role, $morph, $user, $tenantColumn): int {
            $roleIds = fn (QueryBuilder $query) => $query->select(Config::rolesTable() . '.id')
                ->from(Config::rolesTable())
                ->where('name', 'like', Teams::ROLE_PREFIX . '%')
                ->when($tenantColumn !== null, fn (QueryBuilder $roles) => $roles->where(Config::rolesTable() . '.' . $tenantColumn, $tenant));

            $moved = DB::table($table)->whereIn($role, $roleIds)->where($workspace, $from)->get([$morph . ' as type', $user . ' as key']);

            if ($moved->isEmpty()) {
                return 0;
            }

            $pivotRole = $this->registrar->pivotRole;
            $morphKey = Config::morphKey();
            $teamKey = Config::teamForeignKey();

            // A moved user who holds another org role the target would clash with refuses the whole move.
            // The same team held in the target is not another one: it is deleted below.
            $clash = DB::table($table . ' as other')
                ->whereIn('other.' . $pivotRole, $roleIds)
                ->where('other.' . $teamKey, '!=', $from)
                ->whereExists(fn (QueryBuilder $held) => $held->from($table . ' as moving')
                    ->whereColumn('moving.model_type', 'other.model_type')
                    ->whereColumn('moving.' . $morphKey, 'other.' . $morphKey)
                    ->whereIn('moving.' . $pivotRole, $roleIds)
                    ->where('moving.' . $teamKey, $from))
                ->whereNot(fn (QueryBuilder $same) => $same->where('other.' . $teamKey, $to)
                    ->whereExists(fn (QueryBuilder $held) => $held->from($table . ' as moving')
                        ->whereColumn('moving.' . $pivotRole, 'other.' . $pivotRole)
                        ->whereColumn('moving.model_type', 'other.model_type')
                        ->whereColumn('moving.' . $morphKey, 'other.' . $morphKey)
                        ->where('moving.' . $teamKey, $from)));

            if ((string) $to !== (string) Workspace::HOME) {
                $this->reach->whereRelated($clash, 'other.' . $teamKey, $to);
            }

            throw_if($clash->exists(), UserAlreadyInTeam::class, 'A user cannot hold org roles in workspaces that reference each other.');

            // A user who holds the team in the target already keeps that one.
            DB::table($table)->whereIn($role, $roleIds)->where($workspace, $from)
                ->whereExists(fn (QueryBuilder $held) => $held->from($table . ' as held')
                    ->whereColumn('held.' . $this->registrar->pivotRole, $role)
                    ->whereColumn('held.model_type', $morph)
                    ->whereColumn('held.' . Config::morphKey(), $user)
                    ->where('held.' . Config::teamForeignKey(), $to))
                ->delete();

            DB::table($table)->whereIn($role, $roleIds)->where($workspace, $from)->update([$workspace => $to]);

            $partition = $this->registrar->resolvePartition();

            foreach ($moved as $row) {
                foreach ([$from, $to] as $team) {
                    $this->registrar->invalidateModelRoleCacheForIdentityAfterMutation($row->type, $row->key, $partition, $team);
                }
            }

            return $moved->count();
        });
    }

    /**
     * Get the column that holds the name of the team's role.
     */
    public function roleName(): string
    {
        return Config::rolesTable() . '.name';
    }

    /**
     * Get the column that holds the user.
     */
    public function userColumn(): string
    {
        return Config::modelHasRolesTable() . '.' . Config::morphKey();
    }

    /**
     * Get the column that holds the workspace the org role is held in.
     */
    public function workspaceColumn(): string
    {
        return Config::modelHasRolesTable() . '.' . Config::teamForeignKey();
    }

    /**
     * Get the morph class of the users that hold org roles: those of the first guard.
     */
    public function userType(): string
    {
        /** @var class-string<Model> $model */
        $model = Guard::getModelForGuard(AclConfig::guards()[0]);

        return (new $model)->getMorphClass();
    }

    /**
     * Get the key of the team a team role is named for.
     */
    public function teamKey(string $roleName): string
    {
        return substr($roleName, strlen(Teams::ROLE_PREFIX));
    }

    /**
     * Assign the roles to a user in a workspace.
     *
     * @param list<Model> $roles
     */
    public function assign(Model $user, array $roles, int|string $workspace): void
    {
        $this->inWorkspace($workspace, fn () => $user->assignRole(...$roles)); // @phpstan-ignore method.notFound (the user uses HasRoles)
    }

    /**
     * Take the roles from a user in a workspace.
     *
     * @param list<Model> $roles
     */
    public function remove(Model $user, array $roles, int|string $workspace): void
    {
        $this->inWorkspace($workspace, fn () => $user->removeRole(...$roles)); // @phpstan-ignore method.notFound (the user uses HasRoles)
    }

    /**
     * Run the callback with the workspace as the permissions team, which keeps the assignments an org role is; with workspaces off, as it is.
     *
     * @param callable(): mixed $callback
     */
    protected function inWorkspace(int|string $workspace, callable $callback): void
    {
        // Without workspaces the permissions team is the application's own, or none: the package leaves it as it is.
        if (! Workspaces::enabled()) {
            $callback();

            return;
        }

        $previous = $this->registrar->getPermissionsTeamId();

        $this->registrar->setPermissionsTeamId($workspace);

        try {
            $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }
}
