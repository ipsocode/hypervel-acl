<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Concerns;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Support\Config as PermissionConfig;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Access\TeamChains;
use Ipsocode\Acl\Access\TeamRoles;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Events\OrgRoleAdding;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Exceptions\UserNotInTeam;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;

/**
 * Makes a model a team: an organizational role whose members hold its roles under the team's id.
 *
 * @phpstan-require-implements Team
 */
trait IsTeam
{
    /**
     * Keep the cached chains and dependents right as teams are added, moved and deleted, rewrite
     * the role of a moved team and of those below it, and delete a deleted team's roles.
     */
    public static function bootIsTeam(): void
    {
        static::creating(static function (self $team): void {
            $inherit = Config::teamsInheritKey();

            // With workspaces on, a team inherits its tenant's Globals team unless it says otherwise.
            if (Workspaces::enabled() && $team->getAttribute($inherit) === null && $team->getAttribute('name') !== Teams::GLOBALS) {
                $team->setAttribute($inherit, Teams::globals($team->tenant())->getKey());
            }
        });

        static::created(static function (self $team): void {
            $parent = $team->getAttribute(Config::teamsInheritKey());

            app(TeamChains::class)->forgetDependentsAbove($parent);

            DB::afterCommit(static function () use ($team, $parent): void {
                app(TeamChains::class)->forgetDependentsAbove($parent);

                // A team that inherits a team has its permissions from the start.
                if ($parent !== null) {
                    app(TeamRoles::class)->refresh([$team->getKey()]);
                }
            });
        });

        static::deleting(static function (self $team): void {
            $sync = app(TeamChains::class);

            app(TeamRoles::class)->purge($team);
            $sync->forgetChains($team);
            $sync->forgetDependentsAbove($team->getAttribute(Config::teamsInheritKey()));
        });

        static::saved(static function (self $team): void {
            $column = Config::teamsInheritKey();

            if (! $team->wasChanged($column)) {
                return;
            }

            // Read before the save syncs the original: the team it inherited until now.
            $previous = $team->getOriginal($column);
            $parent = $team->getAttribute($column);

            $forget = static function () use ($team, $previous, $parent): void {
                $sync = app(TeamChains::class);

                $sync->forgetChains($team);
                $sync->forgetDependentsAbove($previous);
                $sync->forgetDependentsAbove($parent);
            };

            // After the commit too, so caches built from the old rows in between are dropped.
            $forget();

            DB::afterCommit(static function () use ($team, $forget): void {
                $forget();
                app(TeamRoles::class)->refresh([$team->getKey()]);
            });
        });
    }

    /**
     * Delete the team together with its members' roles, or none of it.
     */
    public function delete(): int|bool|null
    {
        return $this->getConnection()->transaction(fn () => parent::delete());
    }

    /**
     * Get the team whose roles this team also holds.
     */
    public function inheritedTeam(): ?Team
    {
        $key = $this->getAttribute(Config::teamsInheritKey());

        return $key === null ? null : static::query()->whereKey($key)->first();
    }

    /**
     * Get the tenant the team belongs to, or null when acl.tenant is off.
     */
    public function tenant(): int|string|null
    {
        $column = Teams::tenantColumn();

        // Raw, so a column named like this method cannot resolve back to it.
        return $column === null ? null : ($this->getAttributes()[$column] ?? null);
    }

    /**
     * Get the names of the roles assigned to the team itself.
     *
     * @return list<string>
     */
    public function ownRoleNames(): array
    {
        return app(TeamRoles::class)->ownRolesOf($this);
    }

    /**
     * Get the keys of the team's members.
     *
     * @return list<int|string>
     */
    public function memberKeys(): array
    {
        $orgs = app(OrgRoles::class);

        /** @var list<int|string> $keys */
        $keys = $orgs->forTeam($this)->where(PermissionConfig::modelHasRolesTable() . '.model_type', $orgs->userType())->distinct()->pluck($orgs->userColumn())->all();

        return $keys;
    }

    /**
     * Replace the team's own roles.
     *
     * @param list<string> $names
     */
    public function syncTeamRoles(array $names): void
    {
        app(TeamRoles::class)->sync($this, $names);
    }

    /**
     * Add a user to the team, giving the user the team's role.
     *
     * With workspaces on, this is an org role held in the given workspace, the home one by
     * default, applying there and beneath it.
     *
     * @throws UserAlreadyInTeam when the user is in another team of the tenant, or, with workspaces on,
     *                           holds an org role in a workspace that references the given one
     */
    public function addUser(Model $user, int|string|null $workspace = null): void
    {
        $workspaces = Workspaces::enabled();
        $workspace = $workspaces ? ($workspace ?? Workspaces::topKey()) : Workspace::HOME;

        // The framework needs a tenant for the role lookup, and the team's own decides, whichever one the caller acts in.
        Tenant::run($this->tenant(), fn () => DB::transaction(function () use ($user, $workspace, $workspaces): void {
            /** @var string $keyName */
            $keyName = $user->getKeyName();

            // Two concurrent adds for one user would each pass the check below: the user's row serializes them.
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->value($keyName);

            $orgs = app(OrgRoles::class);

            if ($workspaces) {
                app('events')->dispatch(new OrgRoleAdding($this, $user, $workspace));
            } elseif ($orgs->forUser($user, $this->tenant())->where($orgs->roleName(), '!=', Teams::roleName($this))->exists()) {
                // The team's own tenant decides, whichever tenant the caller is acting in.
                throw new UserAlreadyInTeam('A user can be in only one team of a tenant.');
            }

            $orgs->assign($user, app(TeamRoles::class)->of($this), $workspace);
        }));
    }

    /**
     * Move a user's org role of the team from one workspace to another, in one transaction.
     *
     * @throws UserNotInTeam when the user does not hold the team in the workspace it is moved from
     * @throws UserAlreadyInTeam when the user holds an org role that references the workspace it is moved to
     */
    public function moveUser(Model $user, int|string $from, int|string $to): void
    {
        $orgs = app(OrgRoles::class);

        Tenant::run($this->tenant(), fn () => DB::transaction(function () use ($orgs, $user, $from, $to): void {
            /** @var string $keyName */
            $keyName = $user->getKeyName();

            // As in addUser(), the user's row serializes concurrent changes to their org roles.
            $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->value($keyName);

            $held = $orgs->forTeam($this)
                ->where(PermissionConfig::modelHasRolesTable() . '.model_type', $user->getMorphClass())
                ->where($orgs->userColumn(), $user->getKey())
                ->where($orgs->workspaceColumn(), $from)
                ->exists();

            throw_unless($held, UserNotInTeam::class, 'The user does not hold the team in the workspace it is moved from.');

            app('events')->dispatch(new OrgRoleAdding($this, $user, $to, $from));

            $roles = app(TeamRoles::class)->of($this);

            $orgs->remove($user, $roles, $from);
            $orgs->assign($user, $roles, $to);
        }));
    }

    /**
     * Remove a user from the team, taking the team's role away; with workspaces on, only the
     * org roles held in the given workspace or workspaces, or all of the team's when none is given.
     *
     * @param null|int|list<int|string>|string $workspace
     */
    public function removeUser(Model $user, int|string|array|null $workspace = null): void
    {
        $orgs = app(OrgRoles::class);

        Tenant::run($this->tenant(), fn () => DB::transaction(function () use ($orgs, $user, $workspace): void {
            if (! Workspaces::enabled()) {
                $orgs->remove($user, app(TeamRoles::class)->of($this), Workspace::HOME);

                return;
            }

            /** @var list<int|string> $held */
            $held = $orgs->forTeam($this)
                ->where(PermissionConfig::modelHasRolesTable() . '.model_type', $user->getMorphClass())
                ->where($orgs->userColumn(), $user->getKey())
                ->distinct()
                ->pluck($orgs->workspaceColumn())
                ->all();

            $roles = app(TeamRoles::class)->of($this);
            $only = $workspace === null ? null : array_map('strval', Arr::wrap($workspace));

            foreach ($held as $key) {
                if ($only === null || in_array((string) $key, $only, true)) {
                    $orgs->remove($user, $roles, $key);
                }
            }
        }));
    }
}
