<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Concerns;

use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;
use LogicException;

/**
 * Lets an application model be in any number of workspaces, which the package's workspace
 * model holds as a tree: a model is in the workspaces it is attached to and in the ones beneath them.
 *
 * It adds no global scope, so a command or job with no workspace never sees nothing, or everything, silently.
 */
trait InWorkspaces
{
    /**
     * Delete the model's attachments with it.
     */
    public static function bootInWorkspaces(): void
    {
        static::deleted(static function (Model $model): void {
            // A soft-deleted model keeps its workspaces for when it is restored.
            if (! method_exists($model, 'isForceDeleting') || $model->isForceDeleting()) {
                $model->workspaces()->detach(); // @phpstan-ignore method.notFound (the model uses InWorkspaces)
            }
        });
    }

    /**
     * Get the workspaces the model is attached to.
     *
     * @return MorphToMany<Model, $this>
     *
     * @throws LogicException when workspaces are flat, which have no model to attach to
     */
    public function workspaces(): MorphToMany
    {
        $model = Workspaces::model() ?? throw new LogicException('Models are attached to workspaces of the workspace model: set acl.models.workspace.');
        $tenant = Teams::tenantColumn();

        $relation = $this->morphToMany($model, 'model', Workspaces::MODEL_TABLE, 'model_id', Workspaces::MODEL_WORKSPACE);

        return $tenant === null ? $relation : $relation->withPivotValue($tenant, Tenant::required());
    }

    /**
     * Attach the model to a workspace, which it may already be in.
     *
     * @throws \Hypervel\Database\Eloquent\ModelNotFoundException when the workspace is not one of the current tenant
     */
    public function attachToWorkspace(Model|int|string $workspace): void
    {
        $this->workspaces()->syncWithoutDetaching($this->workspaceKeys([$workspace]));
    }

    /**
     * Detach the model from a workspace.
     */
    public function detachFromWorkspace(Model|int|string $workspace): void
    {
        $this->workspaces()->detach($this->workspaceKeys([$workspace]));
    }

    /**
     * Attach the model to exactly the given workspaces.
     *
     * @param list<int|Model|string> $workspaces
     *
     * @throws \Hypervel\Database\Eloquent\ModelNotFoundException when a workspace is not one of the current tenant
     */
    public function syncWorkspaces(array $workspaces): void
    {
        $this->workspaces()->sync($this->workspaceKeys($workspaces));
    }

    /**
     * Limit the query to the models in the workspace: attached to it or to one beneath it.
     *
     * @param Builder<Model> $query
     */
    #[Scope]
    protected function inWorkspace(Builder $query, Model|int|string $workspace): void
    {
        $key = $workspace instanceof Model ? $workspace->getKey() : $workspace;
        $tenant = Teams::tenantColumn();

        $query->whereExists(fn (QueryBuilder $attached) => $attached->from(Workspaces::MODEL_TABLE)
            ->whereColumn(Workspaces::MODEL_TABLE . '.model_id', $query->getModel()->getQualifiedKeyName())
            ->where(Workspaces::MODEL_TABLE . '.model_type', $query->getModel()->getMorphClass())
            ->when($tenant !== null, fn (QueryBuilder $inner) => $inner->where(Workspaces::MODEL_TABLE . '.' . $tenant, Tenant::required()))
            ->whereIn(Workspaces::MODEL_TABLE . '.' . Workspaces::MODEL_WORKSPACE, app(Reach::class)->keysBeneath($key)));
    }

    /**
     * Limit the query to the models in the workspace the request or job acts in.
     *
     * @param Builder<Model> $query
     */
    #[Scope]
    protected function inCurrentWorkspace(Builder $query): void
    {
        $this->inWorkspace($query, Workspace::id());
    }

    /**
     * Get the keys of workspaces of the current tenant, which fail for any that is not one.
     *
     * @param list<int|Model|string> $workspaces
     * @return list<int|string>
     */
    protected function workspaceKeys(array $workspaces): array
    {
        $keys = array_values(array_unique(array_map(fn (Model|int|string $workspace): int|string => $workspace instanceof Model ? $workspace->getKey() : $workspace, $workspaces)));

        Workspaces::query()->findOrFail($keys);

        return $keys;
    }
}
