<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Middleware;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Collection;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Contracts\WorkspaceResolver;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;
use Ipsocode\Acl\Workspaces\RequestWorkspaceResolver;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

class ResolveAcl
{
    public function __construct(
        protected PermissionRegistrar $registrar,
        protected OrgRoles $orgs,
        protected Reach $reach,
        protected WorkspaceResolver $resolver,
    ) {
    }

    /**
     * Set the request's tenant, workspace and permissions team.
     *
     * A signed-in user acts in their tenant, which with acl.tenant on the user model must name through
     * HasTenant, else a LogicException is thrown, and a user without one is refused with 403. Without workspaces
     * they act as the one team of it they are a member of, else the request is refused. With
     * workspaces on, they act in the workspace the request names, else the one of their only org
     * role, else the home workspace, with the org role held there or above it; with none, the
     * request is refused. The permissions team is the workspace the org role covering the request is held in, so
     * the assignment of the team's role is found there. This writes nothing and authorizes nothing.
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var null|Model $user */
        $user = $request->user();

        if ($user !== null) {
            $tenant = Teams::tenantColumn();

            // With tenants on, a request never runs unscoped: the user must name its tenant.
            throw_if($tenant !== null && ! method_exists($user, 'tenantKey'), LogicException::class, 'acl.tenant needs the user model to use the HasTenant trait.');

            if (method_exists($user, 'tenantKey')) {
                $key = $user->tenantKey();

                abort_if($tenant !== null && $key === null, 403, 'The user has no tenant.');

                Tenant::set($key);
            }

            if (Workspaces::enabled()) {
                [$workspace, $membership] = $this->workspace($request, $user);

                Workspace::set($workspace);
            } else {
                $memberships = $this->memberships($user);

                abort_unless($memberships->unique('team')->count() === 1, 403, 'The user is not in exactly one team.');

                /** @var stdClass $membership */
                $membership = $memberships->first();
            }

            $this->registrar->setPermissionsTeamId($membership->workspace);
        }

        return $next($request);
    }

    /**
     * Get the org roles of the user, one row per team and workspace.
     *
     * @return Collection<int, stdClass>
     */
    protected function memberships(Model $user): Collection
    {
        return $this->orgs->forUser($user, Tenant::id())
            ->get([$this->orgs->roleName() . ' as team', $this->orgs->workspaceColumn() . ' as workspace'])
            ->map(fn (stdClass $row): stdClass => (object) ['team' => $this->orgs->teamKey($row->team), 'workspace' => $row->workspace])
            ->unique(fn (stdClass $row): string => $row->team . ':' . $row->workspace)
            ->values();
    }

    /**
     * Get the workspace the request acts in, one an org role of the user covers, and that org role.
     *
     * @return array{int|string, stdClass}
     */
    protected function workspace(Request $request, Model $user): array
    {
        $workspace = $this->resolver->resolve($request);

        if ($workspace === null) {
            $memberships = $this->memberships($user);

            abort_unless($memberships->isNotEmpty(), 403, 'The user holds no org role.');

            $workspace = $memberships->count() === 1 ? $memberships->first()->workspace : Workspace::HOME;
        }

        $membership = $this->orgs->covering($user, Tenant::id(), $workspace);

        // The home workspace covers all, so a workspace that does not exist must be refused apart: it may come from the request, and must not be cached or kept in the session.
        if ($membership !== null && (string) $membership->workspace === (string) Workspace::HOME && ! $this->reach->exists($workspace)) {
            $membership = null;
        }

        if ($membership === null) {
            // A selection kept from before the user's org roles changed must not lock them out.
            $request->hasSession() && $request->session()->forget(RequestWorkspaceResolver::SESSION_KEY);

            abort(403, 'No org role of the user covers the workspace.');
        }

        return [$workspace, $membership];
    }
}
