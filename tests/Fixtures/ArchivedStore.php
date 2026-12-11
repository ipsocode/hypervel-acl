<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Fixtures;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Ipsocode\Acl\Concerns\InWorkspaces;

class ArchivedStore extends Model
{
    use InWorkspaces;
    use SoftDeletes;

    protected ?string $table = 'stores';

    protected array $guarded = [];

    public bool $timestamps = false;
}
