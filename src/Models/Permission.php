<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Models;

use Hypervel\Permission\Models\Permission as BasePermission;
use Ipsocode\Acl\Concerns\HasConfiguredKey;

/**
 * The framework's permission, keyed by acl.key_type; name it in permission.models.permission.
 */
class Permission extends BasePermission
{
    use HasConfiguredKey;
}
