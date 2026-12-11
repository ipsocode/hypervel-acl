<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Workspaces;

use Hypervel\Database\Eloquent\Model;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;

/**
 * What a user can switch between: the tenants they work in, and in the current tenant the teams
 * they hold and every workspace those org roles cover. A fixed number of queries whatever the tree's size.
 */
class UserReach
{
    public function __construct(protected OrgRoles $orgs, protected Reach $reach)
    {
    }

    /**
     * Get the tenants, org roles, workspaces, current place and what is worth switching for a user.
     *
     * @return array<string, mixed>
     */
    public function for(Model $user): array
    {
        $tenant = Tenant::id();
        $workspaces = Workspaces::enabled();

        /** @var list<object{team: string, workspace: int|string}> $held */
        $held = $this->orgs->forUser($user, $tenant)
            // With workspaces off there is no team key on the assignments: every org role is held at home.
            ->get([$this->orgs->roleName() . ' as team', ...($workspaces ? [$this->orgs->workspaceColumn() . ' as workspace'] : [])])
            ->map(fn (object $row): object => (object) ['team' => $this->orgs->teamKey($row->team), 'workspace' => $row->workspace ?? Workspace::HOME])
            ->all();

        $teams = $this->teams(array_column($held, 'team'));
        $covered = $workspaces ? $this->covered(array_column($held, 'workspace')) : [];
        // With workspaces off a user holds one org role, which acts everywhere.
        $covering = $workspaces ? $this->orgs->covering($user, $tenant, Workspace::id()) : ($held[0] ?? null);
        $current = $covered[(string) Workspace::id()] ?? null;
        $tenants = Teams::tenantColumn() === null ? null : Teams::tenantsOf($user);

        return [
            ...($tenants === null ? [] : ['tenants' => $tenants]),
            'org_roles' => array_map(fn (object $role): array => [
                'team' => $teams[$role->team] ?? ['id' => $role->team, 'name' => null],
                'workspace' => $workspaces ? $this->summary($covered[(string) $role->workspace] ?? null, $role->workspace) : null,
            ], $held),
            'workspaces' => array_values($covered),
            'current' => [
                'tenant' => $tenant,
                'workspace' => $workspaces ? ($current['id'] ?? Workspace::id()) : null,
                'team' => $covering === null ? null : ($teams[$covering->team]['id'] ?? $covering->team),
            ],
            'switch' => [
                'tenant' => $tenants !== null && count($tenants) > 1,
                'workspace' => count($covered) > 1,
            ],
        ];
    }

    /**
     * Get the id and name of the teams, by the key their role's name holds.
     *
     * @param list<string> $keys
     * @return array<string, array{id: int|string, name: mixed}>
     */
    protected function teams(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $teams = [];

        foreach (Teams::query()->whereKey($keys)->get() as $team) {
            $teams[(string) $team->getKey()] = ['id' => $team->getKey(), 'name' => $team->getAttribute('name')];
        }

        return $teams;
    }

    /**
     * Get the workspaces the org roles cover, in tree order, keyed by workspace, each with the workspace of the org role that covers it.
     *
     * @param list<int|string> $held
     * @return array<string, array<string, mixed>>
     */
    protected function covered(array $held): array
    {
        if ($held === []) {
            return [];
        }

        if (Workspaces::model() === null) {
            return array_combine(array_map('strval', $held), array_map(fn (int|string $key): array => [
                'id' => $key,
                'name' => null,
                'kind' => null,
                'parent_id' => null,
                'depth' => 0,
                'org_role_workspace_id' => $key,
            ], $held));
        }

        $query = Workspaces::scoped();
        $keyName = $query->getModel()->getQualifiedKeyName();

        $rows = $query->where(function ($inner) use ($held, $keyName): void {
            foreach ($held as $key) {
                $inner->orWhereIn($keyName, $this->reach->keysBeneath($key));
            }
        })->defaultOrder()->get();

        $heldKeys = array_flip(array_map('strval', $held));
        $parent = Workspaces::parentColumn();
        $covered = [];

        // A parent comes before its children in tree order, so it has its org role's workspace by then.
        foreach ($rows as $row) {
            $key = (string) $row->getKey();
            $up = $row->getAttribute($parent);

            $covered[$key] = [
                'id' => $row->getKey(),
                'name' => $row->getAttribute('name'),
                'kind' => $row->getAttribute('kind'),
                'parent_id' => $up,
                'depth' => $row->getAttribute('depth') ?? 0,
                'org_role_workspace_id' => isset($heldKeys[$key]) ? $row->getKey() : ($covered[(string) $up]['org_role_workspace_id'] ?? null),
            ];
        }

        return $covered;
    }

    /**
     * Get the identifying part of a covered workspace, or its key alone when the tree does not hold it.
     *
     * @param null|array<string, mixed> $workspace
     * @return array<string, mixed>
     */
    protected function summary(?array $workspace, int|string $key): array
    {
        return ['id' => $key, 'name' => $workspace['name'] ?? null, 'kind' => $workspace['kind'] ?? null];
    }
}
