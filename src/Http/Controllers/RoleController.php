<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Controllers;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Http\Request;
use Hypervel\Permission\Models\Role as BaseRole;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config as PermissionConfig;
use Hypervel\Routing\Controller;
use Ipsocode\Acl\Http\Resources\RoleResource;
use Ipsocode\Acl\Support\Teams;
use Symfony\Component\HttpFoundation\Response;

class RoleController extends Controller
{
    public function __construct(protected PermissionRegistrar $registrar)
    {
    }

    /**
     * Start a query on the roles application code manages: a team's role is kept by the package.
     *
     * @return Builder<BaseRole>
     */
    protected function roles(): Builder
    {
        return Teams::withoutTeamRoles($this->registrar->getRoleClass()::query());
    }

    public function index(): Response
    {
        return RoleResource::collection($this->roles()->orderBy('name')->get())->response();
    }

    public function store(Request $request): Response
    {
        $data = $request->validate(['name' => ['required', 'string'], 'guard_name' => ['sometimes', 'string']]);

        // A role made through the API is a system role: global, so every team can hold it.
        if (PermissionConfig::teamsEnabled()) {
            $data[$this->registrar->teamsKey] = null;
        }

        return (new RoleResource($this->registrar->getRoleClass()::create($data)))->response()->setStatusCode(201);
    }

    public function show(int|string $role): Response
    {
        return (new RoleResource($this->roles()->with('permissions')->findOrFail($role)))->response();
    }

    public function update(Request $request, int|string $role): Response
    {
        $role = $this->roles()->findOrFail($role);
        $role->update($request->validate(['name' => ['required', 'string']]));

        return (new RoleResource($role))->response();
    }

    public function destroy(int|string $role): Response
    {
        $this->roles()->findOrFail($role)->delete();

        return response()->noContent();
    }

    public function permissions(Request $request, int|string $role): Response
    {
        $data = $request->validate([
            'allowed' => ['present', 'array'],
            'allowed.*' => ['string'],
            'denied' => ['sometimes', 'array'],
            'denied.*' => ['string'],
        ]);

        $role = $this->roles()->findOrFail($role);
        $role->syncPermissionEffects(allowed: $data['allowed'], denied: $data['denied'] ?? []);

        return (new RoleResource($role->load('permissions')))->response();
    }
}
