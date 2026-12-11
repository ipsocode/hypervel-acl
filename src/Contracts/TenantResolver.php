<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Contracts;

use Hypervel\Http\Request;

/**
 * Names the tenant a signed-in user acts in; bind your own to read it from elsewhere.
 */
interface TenantResolver
{
    /**
     * Get the key of the tenant the request acts in, or null when none can be told.
     */
    public function resolve(Request $request): int|string|null;
}
