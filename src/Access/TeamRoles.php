<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Access;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;

/**
 * Keeps each team's role: one role per guard, named by the team's key, whose permissions are
 * those of every role the team holds or inherits.
 */
class TeamRoles
{
    public function __construct(protected PermissionRegistrar $registrar, protected AccessSync $sync)
    {
    }

    /**
     * Rewrite the roles of the teams with the given keys and of every team that inherits them.
     *
     * @param list<int|string> $keys
     */
    public function refresh(array $keys): void
    {
        $all = [];

        foreach (Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->whereKey($keys)->get() as $team) {
            foreach ([$team->getKey(), ...$this->sync->dependents($team)] as $key) {
                $all[(string) $key] = $key;
            }
        }

        if ($all === []) {
            return;
        }

        foreach (Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->whereKey(array_values($all))->get() as $team) {
            $this->write($team);
        }
    }

    /**
     * Rewrite the roles of the teams that hold a role, and of those that inherit them.
     */
    public function refreshHolding(Model $role): void
    {
        $this->refresh($this->holding($role));
    }

    /**
     * Get the keys of the teams that hold a role themselves.
     *
     * @return list<int|string>
     */
    public function holding(Model $role): array
    {
        /** @var list<int|string> $keys */
        $keys = DB::table(Teams::TEAM_ROLE_TABLE)->where($this->registrar->pivotRole, $role->getKey())->pluck(Teams::teamPivotKey())->all();

        return $keys;
    }

    /**
     * Delete a team's roles.
     *
     * @param Model&Team $team
     */
    public function purge(Team $team): void
    {
        $this->asTeamRole($team, function () use ($team): void {
            $this->registrar->getRoleClass()::query()->where('name', Teams::roleName($team))->get()->each->delete();
        });
    }

    /**
     * Write a team's roles from the roles it holds and inherits.
     *
     * A permission any of those roles denies is denied on the team's role.
     *
     * @param Model&Team $team
     */
    protected function write(Team $team): void
    {
        $roles = DB::table(Config::rolesTable())
            ->whereIn('id', DB::table(Teams::TEAM_ROLE_TABLE)->whereIn(Teams::teamPivotKey(), $this->sync->chainOf($team))->select($this->registrar->pivotRole))
            ->pluck('guard_name', 'id')
            ->all();

        $pivots = $roles === [] ? [] : DB::table(Config::roleHasPermissionsTable())
            ->whereIn($this->registrar->pivotRole, array_keys($roles))
            ->get([$this->registrar->pivotPermission, $this->registrar->pivotRole, 'is_denied'])
            ->all();

        /** @var array<string, array{allowed: array<string, int|string>, denied: array<string, int|string>}> $guards */
        $guards = [];

        foreach ($pivots as $pivot) {
            $permission = $pivot->{$this->registrar->pivotPermission};
            $effect = $pivot->is_denied ? 'denied' : 'allowed';

            $guards[$roles[$pivot->{$this->registrar->pivotRole}]][$effect][(string) $permission] = $permission;
        }

        $this->asTeamRole($team, function () use ($team, $roles, $guards): void {
            $roleClass = $this->registrar->getRoleClass();

            // A guard whose roles the team lost keeps its role, empty, so no assignment of it dangles.
            $existing = $roleClass::query()->where('name', Teams::roleName($team))->pluck('guard_name')->all();

            foreach (array_unique([...array_values($roles), ...$existing]) as $guard) {
                $denied = $guards[$guard]['denied'] ?? [];
                $allowed = array_diff_key($guards[$guard]['allowed'] ?? [], $denied);

                $roleClass::findOrCreate(Teams::roleName($team), $guard)->syncPermissionEffects(
                    allowed: array_values($allowed),
                    denied: array_values($denied),
                );
            }
        });
    }

    /**
     * Run the callback where team roles live: in the team's tenant, in the home workspace and with no permissions team.
     *
     * @param Model&Team $team
     * @param Closure(): void $callback
     */
    protected function asTeamRole(Team $team, Closure $callback): void
    {
        $previous = $this->registrar->getPermissionsTeamId();

        $this->registrar->setPermissionsTeamId(null);

        try {
            Tenant::run($team->tenant(), fn () => Workspace::run(Workspace::HOME, $callback));
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }
}
