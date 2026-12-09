<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Models;

use Hypervel\Permission\Models\Role as BaseRole;
use Ipsocode\Acl\Concerns\HasConfiguredKey;

/**
 * The framework's role, keyed by acl.key_type; name it in permission.models.role.
 */
class Role extends BaseRole
{
    use HasConfiguredKey;
}
