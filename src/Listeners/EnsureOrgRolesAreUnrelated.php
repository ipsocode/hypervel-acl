<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Listeners;

use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Events\OrgRoleAdding;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Support\Teams;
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
                ->where($this->orgs->workspaceColumn(), $event->workspace));

        // A moved org role leaves its old workspace, so that one is not compared.
        if ($event->from !== null) {
            $held->whereNot(fn ($query) => $query
                ->where($this->orgs->roleName(), Teams::roleName($event->team))
                ->where($this->orgs->workspaceColumn(), $event->from));
        }

        if ((string) $event->workspace !== (string) Workspace::HOME) {
            $this->reach->whereRelated($held, $this->orgs->workspaceColumn(), $event->workspace);
        }

        throw_if($held->exists(), UserAlreadyInTeam::class, 'A user cannot hold org roles in workspaces that reference each other.');
    }
}
