<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Http\Controllers;

use Closure;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Http\Request;
use Hypervel\Permission\Guard;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config as PermissionConfig;
use Hypervel\Routing\Controller;
use Hypervel\Validation\ValidationException;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Contracts\Team;
use Ipsocode\Acl\Exceptions\UserAlreadyInTeam;
use Ipsocode\Acl\Exceptions\UserNotInTeam;
use Ipsocode\Acl\Http\Requests\SyncRolesRequest;
use Ipsocode\Acl\Http\Requests\TeamRequest;
use Ipsocode\Acl\Http\Resources\TeamResource;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;
use Ipsocode\Acl\Workspaces\Reach;
use Symfony\Component\HttpFoundation\Response;

class TeamController extends Controller
{
    public function __construct(protected PermissionRegistrar $registrar, protected Reach $reach, protected OrgRoles $orgs)
    {
    }

    public function index(): Response
    {
        return TeamResource::collection($this->teams()->orderBy('name')->get())->response();
    }

    public function store(TeamRequest $request): Response
    {
        $team = Teams::query()->create($this->attributes($request, $this->tenant()));

        return (new TeamResource($team))->response()->setStatusCode(201);
    }

    public function show(int|string $team): Response
    {
        return (new TeamResource($this->teams()->findOrFail($team)))->response();
    }

    public function update(TeamRequest $request, int|string $team): Response
    {
        $tenant = $this->tenant();
        $team = $this->teamsOf($tenant)->findOrFail($team);
        $team->update($this->attributes($request, $tenant));

        return (new TeamResource($team))->response();
    }

    public function destroy(int|string $team): Response
    {
        $team = $this->teams()->findOrFail($team);

        abort_if(Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->where(Config::teamsInheritKey(), $team->getKey())->exists(), 409, 'The team is inherited by other teams.');

        $team->delete();

        return response()->noContent();
    }

    public function roles(SyncRolesRequest $request, int|string $team): Response
    {
        $team = $this->teams()->findOrFail($team);
        $team->syncTeamRoles($request->validated('roles'));

        return (new TeamResource($team))->response();
    }

    public function users(int|string $team): Response
    {
        $team = $this->teams()->findOrFail($team);

        return response()->json(['data' => $this->members($team)]);
    }

    public function addUser(Request $request, int|string $team): Response
    {
        $team = $this->teams()->findOrFail($team);
        $input = $request->validate(['user_id' => ['required'], 'workspace' => ['sometimes', 'nullable', $this->workspaceKey(...)]]);
        $user = $this->userModel()::query()->whereKey($input['user_id'])->firstOrFail();
        $workspace = $input['workspace'] ?? Workspace::id();

        if (Workspaces::enabled() && ! $this->reach->reaches($workspace)) {
            throw ValidationException::withMessages(['workspace' => 'The workspace is not one the org role covers.']);
        }

        try {
            $team->addUser($user, $workspace);
        } catch (UserAlreadyInTeam $exception) {
            throw ValidationException::withMessages(['user_id' => $exception->getMessage()]);
        }

        return response()->noContent(201);
    }

    public function moveUser(Request $request, int|string $team, int|string $user): Response
    {
        $team = $this->teams()->findOrFail($team);
        $input = $request->validate(['from' => ['required', $this->workspaceKey(...)], 'to' => ['required', $this->workspaceKey(...)]]);
        $user = $this->userModel()::query()->whereKey($user)->firstOrFail();

        foreach (['from', 'to'] as $end) {
            if (! $this->reach->reaches($input[$end])) {
                throw ValidationException::withMessages([$end => 'The workspace is not one the org role covers.']);
            }
        }

        try {
            $team->moveUser($user, $input['from'], $input['to']);
        } catch (UserNotInTeam $exception) {
            throw ValidationException::withMessages(['from' => $exception->getMessage()]);
        } catch (UserAlreadyInTeam $exception) {
            abort(409, $exception->getMessage());
        }

        return response()->json(['data' => $this->members($team, $user->getKey(), $input['to'])[0]]);
    }

    public function removeUser(Request $request, int|string $team, int|string $user): Response
    {
        $team = $this->teams()->findOrFail($team);
        $user = $this->userModel()::query()->whereKey($user)->firstOrFail();

        if (! Workspaces::enabled()) {
            $team->removeUser($user);
        } elseif ($request->filled('workspace')) {
            $workspace = $request->string('workspace')->toString();

            if (! $this->reach->covers(Workspace::id(), $workspace)) {
                throw ValidationException::withMessages(['workspace' => 'The workspace is not one the org role covers.']);
            }

            $team->removeUser($user, $workspace);
        } else {
            // Without a workspace, the org roles within the reach of the request's own.
            $team->removeUser($user, $this->memberWorkspaces($team, $user->getKey()));
        }

        return response()->noContent();
    }

    /**
     * Validate that a workspace is one key, not a list or an object.
     */
    protected function workspaceKey(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value) && ! is_string($value)) {
            $fail('The workspace must be a workspace key.');
        }
    }

    /**
     * Get the org roles of the team within the reach of the request, one entry each: the user and the workspace it is held in.
     *
     * @param Model&Team $team
     * @return list<array{user: int|string, workspace: null|array{id: int|string, name: mixed, kind: mixed}}>
     */
    protected function members(Team $team, int|string|null $user = null, int|string|null $workspace = null): array
    {
        $workspaces = Workspaces::enabled();
        $column = $this->orgs->workspaceColumn();

        $query = $this->orgs->forTeam($team)
            ->where(PermissionConfig::modelHasRolesTable() . '.model_type', $this->orgs->userType())
            ->when($user !== null, fn (QueryBuilder $inner) => $inner->where($this->orgs->userColumn(), $user))
            ->when($workspace !== null, fn (QueryBuilder $inner) => $inner->where($column, $workspace));

        if ($workspaces) {
            $this->reach->whereBeneath($query, $column, Workspace::id());
        }

        // With workspaces off there is no team key on the assignments: every org role is held at home.
        /** @var list<object{user: int|string, workspace: int|string}> $rows */
        $rows = $query->distinct()
            ->get([$this->orgs->userColumn() . ' as user', ...($workspaces ? [$column . ' as workspace'] : [])])
            ->map(fn (object $row): object => (object) ['user' => $row->user, 'workspace' => $row->workspace ?? Workspace::HOME])
            ->all();

        $named = $workspaces && Workspaces::model() !== null
            ? Workspaces::query()->whereKey(array_unique(array_column($rows, 'workspace')))->get()->keyBy(fn (Model $row): string => (string) $row->getKey())
            : collect();

        return array_map(fn (object $row): array => [
            'user' => $row->user,
            'workspace' => $workspaces ? [
                'id' => $row->workspace,
                'name' => $named->get((string) $row->workspace)?->getAttribute('name'),
                'kind' => $named->get((string) $row->workspace)?->getAttribute('kind'),
            ] : null,
        ], $rows);
    }

    /**
     * Get the workspaces within the reach of the request in which the user holds an org role of the team.
     *
     * @param Model&Team $team
     * @return list<int|string>
     */
    protected function memberWorkspaces(Team $team, int|string $user): array
    {
        /** @var list<int|string> $workspaces */
        $workspaces = $this->membersWithin($team)->where($this->orgs->userColumn(), $user)->distinct()->pluck($this->orgs->workspaceColumn())->all();

        return $workspaces;
    }

    /**
     * Start a query on the team's org roles within the reach of the request.
     *
     * @param Model&Team $team
     */
    protected function membersWithin(Team $team): QueryBuilder
    {
        return $this->reach->whereBeneath($this->orgs->forTeam($team), $this->orgs->workspaceColumn(), Workspace::id());
    }

    /**
     * Get the current tenant, which the current team belongs to, or null with tenants off.
     */
    protected function tenant(): int|string|null
    {
        return Teams::tenantColumn() === null ? null : Tenant::required();
    }

    /**
     * Get the teams of the current tenant.
     *
     * @return Builder<Model&Team>
     */
    protected function teams(): Builder
    {
        return $this->teamsOf($this->tenant());
    }

    /**
     * Get the teams of a tenant.
     *
     * @return Builder<Model&Team>
     */
    protected function teamsOf(int|string|null $tenant): Builder
    {
        $query = Teams::query();
        $column = Teams::tenantColumn();

        return $column === null ? $query : $query->where($column, $tenant);
    }

    /**
     * Get the attributes to save, with the tenant forced to the current team's.
     *
     * @return array<string, mixed>
     */
    protected function attributes(TeamRequest $request, int|string|null $tenant): array
    {
        $attributes = $request->validated();
        $column = Teams::tenantColumn();

        if ($column !== null) {
            $attributes[$column] = $tenant;
        }

        return $attributes;
    }

    /**
     * @return class-string<Model>
     */
    protected function userModel(): string
    {
        /** @var class-string<Model> $model */
        $model = Guard::getModelForGuard(Config::guards()[0]);

        return $model;
    }
}
