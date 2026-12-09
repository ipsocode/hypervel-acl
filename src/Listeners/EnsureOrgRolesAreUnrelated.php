<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Listeners;

use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Events\OrgRoleAdding;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;

class EnsureOrgRolesAreUnrelated
{
    public function __construct(protected Reach $reach, protected OrgRoles $orgs)
    {
    }

    /**
     * Refuse an org role whose workspace is the same as, above or beneath a workspace the user
     * already holds one in, whatever the team. The home workspace is above every other.
     *
     * @throws UserAlreadyInTeam
     */
    public function handle(OrgRoleAdding $event): void
    {
        $held = $this->orgs->forUser($event->user, $event->team->tenant())
            // The same team in the same workspace is added again, not a second org role.
            ->whereNot(fn ($query) => $query
                ->where($this->orgs->roleName(), Teams::roleName($event->team))
                ->where($this->orgs->workspaceColumn(), $event->workspace))
            ->distinct()
            ->pluck($this->orgs->workspaceColumn())
            ->map(fn (int|string $workspace): string => (string) $workspace)
            ->all();

        $related = [
            (string) Workspace::HOME,
            ...array_map('strval', $this->reach->ancestorsOf($event->workspace)),
            ...array_map('strval', Workspaces::descendantKeys([$event->workspace])),
        ];

        if ((string) $event->workspace === (string) Workspace::HOME ? $held !== [] : array_intersect($held, $related) !== []) {
            throw new UserAlreadyInTeam('A user cannot hold org roles in workspaces that reference each other.');
        }
    }
}
