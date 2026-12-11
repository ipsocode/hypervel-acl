<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Fixtures;

use Hypervel\Foundation\Auth\User as Authenticatable;
use Hypervel\Permission\Traits\HasRoles;
use Ipsocode\Acl\Concerns\HasTenant;

// A user whose own row names its tenant in the partition column: the HasTenant default.
class PartitionedUser extends Authenticatable
{
    use HasRoles;
    use HasTenant;

    protected ?string $table = 'users';

    protected array $guarded = [];

    protected string $guard_name = 'web';
}
