<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Support;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\JoinClause;
use Hypervel\NestedSet\Eloquent\QueryBuilder;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;

class Workspaces
{
    public const WRITING_CONTEXT_KEY = '__acl.workspace.writing';

    public const ROOT_CONTEXT_KEY = '__acl.workspace.root';

    public const ROOT_NAME = 'Home';

    /**
     * The table that attaches application models to workspaces.
     */
    public const MODEL_TABLE = 'acl_workspace_models';

    public const MODEL_WORKSPACE = 'workspace_id';

    /**
     * Determine whether workspaces partition the permission tables.
     */
    public static function enabled(): bool
    {
        return Config::workspaceEnabled();
    }

    /**
     * Get the workspace model's column that holds the parent workspace.
     */
    public static function parentColumn(): string
    {
        return 'parent_id';
    }

    /**
     * Get the class of the workspace model, or null when workspaces are flat partitions the application identifies itself.
     *
     * @return null|class-string<Model>
     */
    public static function model(): ?string
    {
        return Config::workspaceModel();
    }

    /**
     * Determine whether the package's workspace model is in use, so the package creates the workspace table.
     */
    public static function usesPackageModel(): bool
    {
        return static::model() === AclWorkspace::class;
    }

    /**
     * Start a query on the workspace model.
     *
     * @return Builder<Model>
     */
    public static function query(): Builder
    {
        /** @var class-string<Model> $model */
        $model = static::model();

        return $model::query();
    }

    /**
     * Determine whether workspaces are a tree of rows, whose root is the home of every org role.
     */
    public static function treed(): bool
    {
        return static::enabled() && static::model() !== null;
    }

    /**
     * Get the key of the workspace that holds an org role given no workspace: the root of the
     * current tenant's tree, or the home workspace when workspaces are flat or off.
     *
     * The root is looked up once per coroutine, by tenant, and created the first time a tenant needs it.
     */
    public static function topKey(): int|string
    {
        if (! static::treed()) {
            return Workspace::HOME;
        }

        $tenant = (string) Tenant::id();

        /** @var array<string, int|string> $roots */
        $roots = CoroutineContext::get(self::ROOT_CONTEXT_KEY, []);

        if (! isset($roots[$tenant])) {
            $roots[$tenant] = static::root()->getKey();

            CoroutineContext::set(self::ROOT_CONTEXT_KEY, $roots);
        }

        return $roots[$tenant];
    }

    /**
     * Get the root of the current tenant's tree, creating it when the tenant has no workspace yet.
     */
    public static function root(): Model
    {
        $find = static fn (): ?Model => static::scoped()->whereIsRoot()->orderBy('_lft')->first();

        return $find() ?? static::write(Tenant::id(), fn (): Model => $find() ?? static::query()->create(['name' => self::ROOT_NAME]));
    }

    /**
     * Start a query on the current tenant's tree of the workspace model, which the nested set's lookups by key need.
     *
     * @return QueryBuilder<Model>
     */
    public static function scoped(): QueryBuilder
    {
        /** @var class-string<Model> $model */
        $model = static::model();
        $column = Teams::tenantColumn();

        /** @var QueryBuilder<Model> $query */
        $query = $model::scoped($column === null ? [] : [$column => Tenant::id()]); // @phpstan-ignore staticMethod.notFound (a workspace model uses HasNode)

        return $query;
    }

    /**
     * Limit a query on the workspace model to a workspace and the ones beneath it, joining the workspace to read its bounds.
     *
     * The nested set looks a key up in a query of its own; this keeps it to the one query. A key that is not in the tree matches nothing. Joining twice needs a different alias for each anchor.
     *
     * @template TModel of Model
     *
     * @param QueryBuilder<TModel> $query
     * @return QueryBuilder<TModel>
     */
    public static function whereBeneath(QueryBuilder $query, int|string $key, string $anchor = '_anchor'): QueryBuilder
    {
        $model = $query->getModel();
        $table = $model->getTable();
        $tenant = Teams::tenantColumn();

        return $query->select($table . '.*')->join($table . ' as ' . $anchor, function (JoinClause $join) use ($model, $table, $key, $tenant, $anchor): void {
            $join->on($table . '._lft', '>=', $anchor . '._lft')
                ->on($table . '._rgt', '<=', $anchor . '._rgt')
                ->where($anchor . '.' . $model->getKeyName(), '=', $key);

            if ($tenant !== null) {
                $join->on($table . '.' . $tenant, '=', $anchor . '.' . $tenant);
            }
        });
    }

    /**
     * Run a change of a tenant's tree in a transaction, one writer at a time per tenant.
     *
     * Run inside another change in the same coroutine, the callback just runs: the lock is not reentrant.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public static function write(int|string|null $tenant, Closure $callback): mixed
    {
        if (CoroutineContext::get(self::WRITING_CONTEXT_KEY) === true) {
            return $callback();
        }

        return Cache::lock('acl:workspace-tree:' . ($tenant ?? ''), 10)->block(5, function () use ($callback): mixed {
            CoroutineContext::set(self::WRITING_CONTEXT_KEY, true);

            try {
                return DB::transaction($callback);
            } finally {
                CoroutineContext::forget(self::WRITING_CONTEXT_KEY);
            }
        });
    }
}
