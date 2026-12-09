<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Testbench\Concerns\WithWorkbench;
use Hypervel\Testbench\TestCase as BaseTestCase;
use Ipsocode\Acl\Access\OrgRoles;
use Ipsocode\Acl\Access\TeamRoles;
use Ipsocode\Acl\Http\Middleware\ResolveAcl;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\Permission;
use Ipsocode\Acl\Models\Role;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tenant;
use Ipsocode\Acl\Workspace;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;
use Workbench\App\Models\User;

use function Hypervel\Testbench\default_migration_path;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;
    use WithWorkbench;

    protected function defineEnvironment(Application $app): void
    {
        $config = $app->get('config');

        $config->set('permission.events_enabled', true);
        // Without workspaces the package needs no permission teams, so a test host has none unless it asks.
        $config->set('permission.teams', false);
        $config->set('permission.models.team', null);
        $config->set('acl.models.team', AclTeam::class);
        $config->set('permission.models.role', Role::class);
        $config->set('permission.models.permission', Permission::class);
        $config->set('acl.routes.enabled', true);
        $config->set('acl.routes.middleware', ['auth:web']);
        $config->set('permission.enable_wildcard_permission', true);
    }

    /**
     * Run a request as the user, with the test's session, through ResolveAcl, which brings a
     * stale member up to date.
     */
    protected function nextRequest(Model $user): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $request->setHypervelSession($this->app->make('session')->driver());

        $this->app->make(ResolveAcl::class)->handle($request, fn (): Response => new Response);
    }

    /**
     * Get the names of the roles whose permissions a member holds through the team's role in a workspace, or none for a user who holds no org role there.
     *
     * @return list<string>
     */
    protected function rolesOf(User $user, AclTeam $team, int|string $workspace = Workspace::HOME): array
    {
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId($workspace);

        return User::find($user->id)->hasRole(Teams::roleName($team))
            ? collect($this->app->make(TeamRoles::class)->rolesFor($team))->sort()->values()->all()
            : [];
    }

    /**
     * Start a query on the org roles a user holds in the current tenant.
     */
    protected function orgRoles(User $user): QueryBuilder
    {
        return $this->app->make(OrgRoles::class)->forUser($user, Tenant::id());
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom([
            default_migration_path(),
            // The framework's own permission tables; the package loads its team table itself.
            dirname((new ReflectionClass(PermissionRegistrar::class))->getFileName()) . '/../database/migrations',
        ]);
    }
}
