<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Fixtures;

use Hypervel\Database\Eloquent\Model;
use Ipsocode\Acl\Concerns\InWorkspaces;

/**
 * An application model that is in workspaces.
 */
class Store extends Model
{
    use InWorkspaces;

    protected array $guarded = [];

    public bool $timestamps = false;
}
