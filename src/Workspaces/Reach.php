<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Workspaces;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\NestedSet\Eloquent\QueryBuilder as NestedSetBuilder;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Workspace;

/**
 * Where an org role applies: the workspace it is held in and every workspace beneath it, the
 * home workspace being above all. Ancestors and descendants are read from the tree's bounds.
 */
class Reach
{
    public function __construct(protected PermissionRegistrar $registrar)
    {
    }

    /**
     * Get the keys of a workspace and of the ones above it, nearest first.
     *
     * @return list<int|string>
     */
    public function ancestorsOf(int|string $workspace): array
    {
        if ((string) $workspace === (string) Workspace::HOME || Workspaces::model() === null) {
            return [$workspace];
        }

        $query = Workspaces::scoped()->whereAncestorOrSelf($workspace);

        /** @var string $keyName */
        $keyName = $query->getModel()->getKeyName();

        /** @var list<int|string> $keys */
        $keys = $query->orderByDesc('depth')->pluck($keyName)->all();

        return $keys;
    }

    /**
     * Determine whether the workspace exists for the current tenant: the home one always, and one
     * the application identifies itself, which has no table to check, as far as it can be told.
     */
    public function exists(int|string $workspace): bool
    {
        if ((string) $workspace === (string) Workspace::HOME || Workspaces::model() === null) {
            return true;
        }

        return Workspaces::query()->whereKey($workspace)->exists();
    }

    /**
     * Determine whether the workspace exists and the one the request acts in covers it.
     */
    public function reaches(int|string $workspace): bool
    {
        return $this->covers(Workspace::id(), $workspace) && $this->exists($workspace);
    }

    /**
     * Determine whether an org role held in one workspace applies in another.
     */
    public function covers(int|string $held, int|string $workspace): bool
    {
        if ((string) $held === (string) Workspace::HOME) {
            return true;
        }

        if (Workspaces::model() === null) {
            return (string) $held === (string) $workspace;
        }

        return Workspaces::scoped()->whereAncestorOrSelf($workspace)->whereKey($held)->exists();
    }

    /**
     * Get the keys of a workspace and of the ones beneath it, the home workspace covering the whole tree.
     *
     * @return list<int|string>
     */
    public function beneath(int|string $workspace): array
    {
        if (Workspaces::model() === null) {
            return [$workspace];
        }

        $home = (string) $workspace === (string) Workspace::HOME;
        $query = $home ? Workspaces::query() : Workspaces::whereBeneath(Workspaces::scoped(), $workspace);

        /** @var string $keyName */
        $keyName = $home ? $query->getModel()->getKeyName() : $query->getModel()->getQualifiedKeyName();

        return [...($home ? [Workspace::HOME] : []), ...array_values($query->pluck($keyName)->all())];
    }

    /**
     * Limit a query on a column that holds workspace keys to the workspace and the ones beneath it, in the query itself.
     *
     * The home workspace is not one: a caller acting in it has no limit to apply.
     */
    public function whereBeneath(QueryBuilder $query, string $column, int|string $workspace): QueryBuilder
    {
        return Workspaces::model() === null
            ? $query->where($column, $workspace)
            : $query->whereIn($column, $this->keysBeneath($workspace));
    }

    /**
     * Limit a query on a column that holds workspace keys to the ones an org role held there covers
     * the workspace from: the home workspace, the workspace itself and the ones above it.
     */
    public function whereCovering(QueryBuilder $query, string $column, int|string $workspace): QueryBuilder
    {
        if (Workspaces::model() === null) {
            return $query->whereIn($column, [Workspace::HOME, $workspace]);
        }

        return $query->where(fn (QueryBuilder $inner) => $inner
            ->where($column, Workspace::HOME)
            ->orWhereIn($column, $this->keysAbove($workspace)));
    }

    /**
     * Limit a query on a column that holds workspace keys to the ones an org role held in the workspace
     * would clash with: the home workspace, the workspace itself, the ones above it and the ones beneath it.
     */
    public function whereRelated(QueryBuilder $query, string $column, int|string $workspace): QueryBuilder
    {
        if (Workspaces::model() === null) {
            return $query->whereIn($column, [Workspace::HOME, $workspace]);
        }

        return $query->where(fn (QueryBuilder $inner) => $inner
            ->where($column, Workspace::HOME)
            ->orWhereIn($column, $this->keysAbove($workspace))
            ->orWhereIn($column, $this->keysBeneath($workspace)));
    }

    /**
     * Start a query for the keys of a workspace and the ones above it.
     *
     * @return Builder<Model>
     */
    public function keysAbove(int|string $workspace): Builder
    {
        $query = Workspaces::scoped()->whereAncestorOrSelf($workspace);

        return $query->select($query->getModel()->getKeyName());
    }

    /**
     * Start a query for the keys of a workspace and the ones beneath it.
     *
     * @return Builder<Model>
     */
    public function keysBeneath(int|string $workspace): Builder
    {
        $query = Workspaces::whereBeneath(Workspaces::scoped(), $workspace);

        return $query->select($query->getModel()->getQualifiedKeyName());
    }

    /**
     * Limit a workspace query to the workspace the request acts in and the ones beneath it; the
     * home workspace covers the whole tree.
     *
     * @return NestedSetBuilder<Model>
     */
    public function within(): NestedSetBuilder
    {
        return (string) Workspace::id() === (string) Workspace::HOME ? Workspaces::scoped() : Workspaces::whereBeneath(Workspaces::scoped(), Workspace::id());
    }

    /**
     * Delete the org roles, other assignments and own roles of a workspace about to be deleted.
     *
     * Run it inside the delete's transaction: the workspace may still refuse to go.
     *
     * @param AclWorkspace $workspace
     */
    public function workspaceRemoved(Model $workspace): void
    {
        $key = $workspace->getKey();
        $roles = Config::modelHasRolesTable();
        $permissions = Config::modelHasPermissionsTable();

        $holders = DB::table($roles)->where(Config::teamForeignKey(), $key)->select('model_type', Config::morphKey())
            ->union(DB::table($permissions)->where(Config::teamForeignKey(), $key)->select('model_type', Config::morphKey()))
            ->get();

        $previous = $this->registrar->getPermissionsTeamId();

        $this->registrar->setPermissionsTeamId($key);

        try {
            foreach ($holders as $holder) {
                /** @var class-string<Model> $type */
                $type = Relation::getMorphedModel($holder->model_type) ?? $holder->model_type;

                $model = $type::query()->find($holder->{Config::morphKey()});

                // The org roles go through removeRole(), so the framework drops its cached assignments of the user.
                $model?->syncRoles([]); // @phpstan-ignore method.notFound (a holder of assignments uses HasRoles)
                $model?->syncPermissions([]); // @phpstan-ignore method.notFound (a holder of assignments uses HasPermissions)
            }
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }

        $this->registrar->getRoleClass()::query()->where($this->registrar->teamsKey, $key)->get()->each->delete();
    }
}
