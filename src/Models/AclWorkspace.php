<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Models;

use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Model;
use Hypervel\NestedSet\Eloquent\QueryBuilder;
use Hypervel\NestedSet\HasNode;
use Ipsocode\Acl\Concerns\BelongsToTenant;
use Ipsocode\Acl\Concerns\HasConfiguredKey;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspaces\Reach;

#[Unguarded]
class AclWorkspace extends Model
{
    use BelongsToTenant;
    use HasConfiguredKey;
    use HasNode {
        save as saveNode;
    }

    protected array $casts = ['meta' => 'array'];

    /**
     * Delete the workspace's org roles, other assignments and own roles with it.
     */
    protected static function booted(): void
    {
        static::deleting(static fn (self $workspace) => app(Reach::class)->workspaceRemoved($workspace));
    }

    /**
     * Save the workspace as a change of its tenant's tree: serialized, and in a transaction.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    public function save(array $options = []): bool
    {
        $column = Teams::tenantColumn();

        // The tree is the tenant's, so it must be named before the tree is touched, which is before the creating event.
        if ($column !== null && $this->getAttribute($column) === null) {
            $this->setAttribute($column, Tenant::required());
        }

        return Workspaces::write($this->treeTenant(), fn (): bool => $this->saveNode($options));
    }

    /**
     * Delete the workspace together with its teams' org roles, roles and permissions, or none of it.
     */
    public function delete(): int|bool|null
    {
        return Workspaces::write($this->treeTenant(), fn () => parent::delete());
    }

    /**
     * Get the table name: table_names.workspace, else acl_workspaces.
     */
    public function getTable(): string
    {
        return Config::workspaceTable();
    }

    /**
     * Get the attributes that partition the trees: the tenant, so each tenant has a tree of its own.
     *
     * @return array<int, string>
     */
    protected function getScopeAttributes(): array
    {
        $column = Teams::tenantColumn();

        return $column === null ? [] : [$column];
    }

    /**
     * Fire the deleting event of each workspace beneath a deleted one, so its org roles go with it.
     */
    protected function shouldFireDescendantEvents(): bool
    {
        return true;
    }

    /**
     * Get the tenant whose tree this workspace is in, for the lock that serializes its writes.
     */
    protected function treeTenant(): int|string|null
    {
        $column = Teams::tenantColumn();

        return $column === null ? null : ($this->getAttribute($column) ?? Tenant::id());
    }

    /**
     * Limit the query to the given workspace and the ones beneath it.
     *
     * @param QueryBuilder<static> $query
     */
    #[Scope]
    protected function under(QueryBuilder $query, int|string $key): void
    {
        Workspaces::whereBeneath($query, $key);
    }
}
