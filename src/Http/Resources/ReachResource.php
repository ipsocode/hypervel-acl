<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Resources;

use Hypervel\Http\Resources\Json\JsonResource;

/**
 * What the signed-in user can switch between, from Workspaces\UserReach.
 */
class ReachResource extends JsonResource
{
    /**
     * @param mixed $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        /** @var array<string, mixed> $reach */
        $reach = $this->resource;

        return $reach;
    }
}
