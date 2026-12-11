<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tenants;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Ipsocode\Acl\Contracts\TenantResolver;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Workspaces\RequestWorkspaceResolver;

class RequestTenantResolver implements TenantResolver
{
    /**
     * The session entry holding the tenant the user last selected.
     */
    public const SESSION_KEY = 'acl:tenant';

    /**
     * Get the tenant from the X-Tenant header or the tenant route parameter, and keep it in the
     * session as the user's selection; without either, the selection kept there, then the user's
     * own tenant, then the only tenant in which the user holds an org role. An empty header
     * forgets the selection.
     *
     * A tenant the user holds no org role in is refused with 403 and leaves the selection as it
     * was, and a selection that no longer holds is forgotten. Switching tenants forgets the
     * workspace selection, which belongs to the tenant left.
     */
    public function resolve(Request $request): int|string|null
    {
        /** @var Model $user */
        $user = $request->user();
        $session = $request->hasSession() ? $request->session() : null;
        $selected = $session?->get(self::SESSION_KEY);
        $selected = is_int($selected) || is_string($selected) ? $selected : null;
        $named = $request->header('X-Tenant');

        if ($named === '') {
            $session?->forget(self::SESSION_KEY);
            $selected = $named = null;
        }

        $named ??= $request->route('tenant');

        if (is_int($named) || (is_string($named) && $named !== '')) {
            abort_unless($this->holdsRole($user, $named), 403, 'The user holds no org role in the tenant.');

            if ((string) $named !== (string) ($selected ?? $user->tenantKey())) { // @phpstan-ignore method.notFound (ResolveAcl checked the user uses HasTenant)
                $session?->forget(RequestWorkspaceResolver::SESSION_KEY);
            }

            $session?->put(self::SESSION_KEY, $named);

            return $named;
        }

        if ($selected !== null) {
            if ($this->holdsRole($user, $selected)) {
                return $selected;
            }

            // A selection kept from before the user's org roles changed must not lock them out.
            $session?->forget(self::SESSION_KEY);
        }

        $home = $user->tenantKey(); // @phpstan-ignore method.notFound (ResolveAcl checked the user uses HasTenant)

        if ($home !== null) {
            return $home;
        }

        $tenants = Teams::tenantsOf($user);

        return count($tenants) === 1 ? $tenants[0] : null;
    }

    /**
     * Determine whether the user holds an org role in the tenant.
     */
    protected function holdsRole(Model $user, int|string $tenant): bool
    {
        return in_array((string) $tenant, array_map('strval', Teams::tenantsOf($user)), true);
    }
}
