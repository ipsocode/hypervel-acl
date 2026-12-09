<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Access;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Exceptions\RoleDoesNotExist;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Support\Config as AclConfig;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;

/**
 * Keeps each team's role: one role per guard, named by the team's key, whose permissions are
 * those of every role the team holds or inherits.
 */
class TeamRoles
{
    public function __construct(protected PermissionRegistrar $registrar, protected TeamChains $chains)
    {
    }

    /**
     * Get the role names a team's members end up with.
     *
     * The team's own roles and those of the teams it inherits.
     *
     * @param Model&Team $team
     * @return list<string>
     */
    public function rolesFor(Team $team): array
    {
        return $this->namesHeldBy($this->chains->chainOf($team));
    }

    /**
     * Get the role names a team holds itself, without those it inherits.
     *
     * @param Model&Team $team
     * @return list<string>
     */
    public function ownRolesOf(Team $team): array
    {
        return $this->namesHeldBy([$team->getKey()]);
    }

    /**
     * Replace the roles a team holds, and rewrite the team's role and those of the teams that inherit it once the change commits.
     *
     * The names are those of roles of the configured guards that are global or the team's own.
     *
     * @param Model&Team $team
     * @param list<string> $names
     * @throws RoleDoesNotExist when a name is no such role
     */
    public function sync(Team $team, array $names): void
    {
        $guards = AclConfig::guards();
        $column = $this->registrar->teamsKey;
        $roleClass = $this->registrar->getRoleClass();

        /** @var array<string, int|string> $keys */
        $keys = Tenant::run($team->tenant(), fn () => Workspace::run(Workspace::HOME, fn () => Teams::withoutTeamRoles($roleClass::query())
            ->whereIn('name', $names)
            ->whereIn('guard_name', $guards)
            ->when(Config::teamsEnabled(), fn ($query) => $query->where(fn ($inner) => $inner->whereNull($column)->orWhere($column, $team->getKey())))
            ->get()
            ->mapWithKeys(fn (Model $role): array => [$role->getAttribute('name') => $role->getKey()])
            ->all()));

        foreach ($names as $name) {
            if (! isset($keys[$name])) {
                throw RoleDoesNotExist::named($name, implode(', ', $guards));
            }
        }

        $keys = array_values($keys);

        DB::transaction(function () use ($team, $keys): void {
            $held = DB::table(Teams::TEAM_ROLE_TABLE)->where(Teams::TEAM_ROLE_TEAM, $team->getKey());

            (clone $held)->whereNotIn(Teams::TEAM_ROLE_ROLE, $keys)->delete();

            DB::table(Teams::TEAM_ROLE_TABLE)->insertOrIgnore(array_map(
                fn (int|string $key): array => [Teams::TEAM_ROLE_TEAM => $team->getKey(), Teams::TEAM_ROLE_ROLE => $key],
                $keys,
            ));
        });

        DB::afterCommit(fn () => $this->refresh([$team->getKey()]));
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
            foreach ([$team->getKey(), ...$this->chains->dependents($team)] as $key) {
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
        $keys = DB::table(Teams::TEAM_ROLE_TABLE)->where(Teams::TEAM_ROLE_ROLE, $role->getKey())->pluck(Teams::TEAM_ROLE_TEAM)->all();

        return $keys;
    }

    /**
     * Get a team's roles, one per guard, writing them first when it has none.
     *
     * @param Model&Team $team
     * @return list<Model>
     */
    public function of(Team $team): array
    {
        $roles = $this->query($team, fn () => $this->registrar->getRoleClass()::query()->where('name', Teams::roleName($team))->get()->all());

        if ($roles === []) {
            $this->write($team);

            $roles = $this->query($team, fn () => $this->registrar->getRoleClass()::query()->where('name', Teams::roleName($team))->get()->all());
        }

        return array_values($roles);
    }

    /**
     * Delete a team's roles, taking them from the members who hold them.
     *
     * @param Model&Team $team
     */
    public function purge(Team $team): void
    {
        $this->query($team, function () use ($team): void {
            $this->registrar->getRoleClass()::query()->where('name', Teams::roleName($team))->get()->each->delete();
        });
    }

    /**
     * Get the names of the roles the given teams hold.
     *
     * @param list<int|string> $keys
     * @return list<string>
     */
    protected function namesHeldBy(array $keys): array
    {
        $held = DB::table(Teams::TEAM_ROLE_TABLE)
            ->whereIn(Teams::TEAM_ROLE_TEAM, $keys)
            ->select(Teams::TEAM_ROLE_ROLE);

        /** @var list<string> $names */
        $names = DB::table(Config::rolesTable())->whereIn('id', $held)->distinct()->pluck('name')->all();

        return $names;
    }

    /**
     * Write a team's roles from the roles it holds and inherits: one per guard of those roles, and one for the first guard.
     *
     * A permission any of those roles denies is denied on the team's role. A team that holds
     * nothing keeps its role, empty, so a member's assignment of it never dangles.
     *
     * @param Model&Team $team
     */
    protected function write(Team $team): void
    {
        $roles = DB::table(Config::rolesTable())
            ->whereIn('id', DB::table(Teams::TEAM_ROLE_TABLE)->whereIn(Teams::TEAM_ROLE_TEAM, $this->chains->chainOf($team))->select(Teams::TEAM_ROLE_ROLE))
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

        $this->query($team, function () use ($team, $roles, $guards): void {
            $roleClass = $this->registrar->getRoleClass();
            $existing = $roleClass::query()->where('name', Teams::roleName($team))->pluck('guard_name')->all();

            foreach (array_unique([AclConfig::guards()[0], ...array_values($roles), ...$existing]) as $guard) {
                $denied = $guards[$guard]['denied'] ?? [];
                $allowed = array_diff_key($guards[$guard]['allowed'] ?? [], $denied);

                $role = $roleClass::findOrCreate(Teams::roleName($team), $guard);

                // A new role with no permissions has nothing to write.
                if ($role->wasRecentlyCreated && $allowed === [] && $denied === []) {
                    continue;
                }

                $role->syncPermissionEffects(allowed: array_values($allowed), denied: array_values($denied));
            }
        });
    }

    /**
     * Run the callback where team roles live: in the team's tenant and with no permissions team.
     *
     * @template TReturn
     *
     * @param Model&Team $team
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    protected function query(Team $team, Closure $callback): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();

        $this->registrar->setPermissionsTeamId(null);

        try {
            return Tenant::run($team->tenant(), $callback);
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }
}
