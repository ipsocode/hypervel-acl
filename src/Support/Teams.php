<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Support;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Tenant;
use RuntimeException;

class Teams
{
    public const TEAM_ROLE_TABLE = 'acl_team_role';

    public const TEAM_ROLE_TEAM = 'team_id';

    public const TEAM_ROLE_ROLE = 'role_id';

    /**
     * The start of the name of a team's role, which the package keeps and application code must not edit.
     */
    public const ROLE_PREFIX = 'acl-team:';

    /**
     * The name of the team each tenant has for the roles everyone in it holds.
     */
    public const GLOBALS = 'Globals';

    /**
     * The name of the tenant scope, which `BelongsToTenant` registers and the unscoped queries remove.
     */
    public const TENANT_SCOPE = 'acl_tenant';

    /**
     * Get the class of the team model: acl.models.team, else the package's.
     *
     * @return class-string<Model&Team>
     */
    public static function model(): string
    {
        /** @var class-string<Model&Team> $model */
        $model = Config::teamModel() ?? AclTeam::class;

        return $model;
    }

    /**
     * Get the name of a team's role: the prefix and the team's key, never its display name.
     *
     * @param Model&Team $team
     */
    public static function roleName(Team $team): string
    {
        return self::ROLE_PREFIX . $team->getKey();
    }

    /**
     * Determine whether a role is a team's role, which the package keeps.
     */
    public static function isTeamRole(Model $role): bool
    {
        return str_starts_with((string) $role->getAttribute('name'), self::ROLE_PREFIX);
    }

    /**
     * Keep the roles that are not a team's: those application code assigns and edits.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    public static function withoutTeamRoles(Builder $query): Builder
    {
        return $query->where('name', 'not like', self::ROLE_PREFIX . '%');
    }

    /**
     * Determine whether the package's team model is in use, so the package creates the team table.
     */
    public static function usesPackageModel(): bool
    {
        return static::model() === AclTeam::class;
    }

    /**
     * Get the tenant column of the team and permission tables, or null when acl.tenant is off.
     *
     * @throws RuntimeException when acl.tenant is on and acl.column_names.tenant_foreign_key names no column
     */
    public static function tenantColumn(): ?string
    {
        if (! Config::tenantEnabled()) {
            return null;
        }

        $column = Config::tenantForeignKey();

        throw_if($column === null || $column === '', 'Error: tenant_foreign_key on config/acl.php not loaded. Run [php artisan config:clear] and try again.');

        return $column;
    }

    /**
     * Get the tenants in which a user holds org roles: one query on the user's assignments, across partitions.
     *
     * @return list<int|string>
     */
    public static function tenantsOf(Model $user): array
    {
        return Container::getInstance()->make(OrgRoles::class)->tenantsOf($user);
    }

    /**
     * Move every org role held in one workspace of the current tenant to another, and return how many
     * moved. A user who already holds the team in the target keeps that one.
     *
     * @throws UserAlreadyInTeam when a moved user holds another org role that references the target
     */
    public static function moveWorkspace(int|string $from, int|string $to): int
    {
        $column = static::tenantColumn();

        return Container::getInstance()->make(OrgRoles::class)->moveWorkspace($column === null ? null : Tenant::required(), $from, $to);
    }

    /**
     * Get the tenant's Globals team, creating it: with workspaces on, a team without an inherited
     * team inherits it, so its roles are held by everyone in the tenant.
     *
     * @return Model&Team
     */
    public static function globals(int|string|null $tenant = null): Model
    {
        $column = static::tenantColumn();
        $tenant ??= $column === null ? null : Tenant::required();

        $query = static::query()->withoutGlobalScope(self::TENANT_SCOPE);
        $attributes = ['name' => self::GLOBALS, ...($column === null ? [] : [$column => $tenant])];

        // Concurrent first calls can both miss, so a lost insert reads back the row that won.
        return (clone $query)->where($attributes)->first() ?? $query->createOrFirst($attributes);
    }

    /**
     * Start a query on the team model.
     *
     * @return Builder<Model&Team>
     */
    public static function query(): Builder
    {
        return static::model()::query();
    }
}
