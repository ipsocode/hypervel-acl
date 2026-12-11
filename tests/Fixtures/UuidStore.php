<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Fixtures;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Ipsocode\Acl\Concerns\InWorkspaces;

class UuidStore extends Model
{
    use HasUuids;
    use InWorkspaces;

    protected ?string $table = 'stores';

    protected array $guarded = [];

    public bool $timestamps = false;
}
