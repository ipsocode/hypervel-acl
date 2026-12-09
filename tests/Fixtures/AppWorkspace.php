<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Fixtures;

use Hypervel\Database\Eloquent\Model;
use Hypervel\NestedSet\HasNode;
use Ipsocode\Acl\Support\Teams;

/**
 * A workspace model an application owns, without the package's scopes.
 */
class AppWorkspace extends Model
{
    use HasNode;

    protected ?string $table = 'acl_workspaces';

    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * @return array<int, string>
     */
    protected function getScopeAttributes(): array
    {
        $column = Teams::tenantColumn();

        return $column === null ? [] : [$column];
    }
}
