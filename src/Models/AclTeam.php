<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Models;

use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Model;
use Ipsocode\Acl\Concerns\BelongsToTenant;
use Ipsocode\Acl\Concerns\HasConfiguredKey;
use Ipsocode\Acl\Concerns\IsTeam;
use Ipsocode\Acl\Contracts\Team as TeamContract;

#[Unguarded]
class AclTeam extends Model implements TeamContract
{
    use BelongsToTenant;
    use HasConfiguredKey;
    use IsTeam;

    // @phpstan-ignore hypervel.legacyModelProperty (a subclass's own #[Table] would replace this class's, losing the table name)
    protected ?string $table = 'acl_teams';

    protected array $casts = ['meta' => 'array'];
}
