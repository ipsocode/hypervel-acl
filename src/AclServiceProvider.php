<?php

declare(strict_types=1);

namespace Ipsocode\Acl;

use Hypervel\Console\Events\ArtisanStarting;
use Hypervel\Console\Events\BeforeHandle;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Contracts\Role as RoleContract;
use Hypervel\Permission\Events\PermissionAttachedEvent;
use Hypervel\Permission\Events\PermissionDetachedEvent;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\File;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use InvalidArgumentException;
use Ipsocode\Acl\Access\TeamRoles;
use Ipsocode\Acl\Console\MakeAclSeederCommand;
use Ipsocode\Acl\Console\SetupCommand;
use Ipsocode\Acl\Console\StatusCommand;
use Ipsocode\Acl\Contracts\WorkspaceResolver;
use Ipsocode\Acl\Events\OrgRoleAdding;
use Ipsocode\Acl\Http\Middleware\ResolveAcl;
use Ipsocode\Acl\Http\UiAssets;
use Ipsocode\Acl\Listeners\EnsureOrgRolesAreUnrelated;
use Ipsocode\Acl\Permission\TenantPermissionRegistrar;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\Frontend;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Workspaces\RequestWorkspaceResolver;
use LogicException;
use Symfony\Component\Console\Input\InputOption;

class AclServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/acl.php', 'acl');

        // Unbound in the framework, so this replaces the auto-singleton every caller resolves.
        $this->app->singleton(PermissionRegistrar::class, TenantPermissionRegistrar::class);

        $this->app->singleton(WorkspaceResolver::class, RequestWorkspaceResolver::class);

        // The framework reads the partition whenever it queries or caches; without one set, the home workspace.
        if (Workspaces::enabled()) {
            PermissionRegistrar::resolvePartitionUsing(Workspaces::column(), static fn (): int|string => Workspace::id());
        }
    }

    public function boot(): void
    {
        // Console commands, acl:setup among them, run before teams are configured.
        if (! $this->app->runningInConsole()) {
            $this->assertTeamsConfigured();
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/acl.php' => config_path('acl.php')], 'acl-config');

            $this->publishesMigrations([
                __DIR__ . '/../database/migrations/2026_10_29_000002_create_acl_teams_table.php' => database_path('migrations/2026_10_29_000002_create_acl_teams_table.php'),
                __DIR__ . '/../database/migrations/2026_10_29_000003_create_acl_organizations_table.php' => database_path('migrations/2026_10_29_000003_create_acl_organizations_table.php'),
                __DIR__ . '/../database/migrations/2026_10_29_000004_create_acl_workspaces_table.php' => database_path('migrations/2026_10_29_000004_create_acl_workspaces_table.php'),
                __DIR__ . '/../database/migrations/2026_10_29_000005_create_acl_team_role_table.php' => database_path('migrations/2026_10_29_000005_create_acl_team_role_table.php'),
            ], 'acl-migrations');

            $this->publishes([__DIR__ . '/../dist' => public_path('vendor/acl')], 'acl-assets');
            $this->publishes($this->reactPages(), 'acl-react');

            $this->commands([MakeAclSeederCommand::class, SetupCommand::class, StatusCommand::class]);

            $this->registerConsoleOptions();
        }

        // With no team model of its own, the application uses the package's, whose table this creates.
        if (Teams::usesPackageModel()) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/2026_10_29_000002_create_acl_teams_table.php');
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/2026_10_29_000005_create_acl_team_role_table.php');
        }

        if (Workspaces::enabled() && Workspaces::usesPackageModel()) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/2026_10_29_000004_create_acl_workspaces_table.php');
        }

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/2026_10_29_000003_create_acl_organizations_table.php');

        $this->registerListeners();

        // @phpstan-ignore hypervel.untypedConfigRead (any truthy value counts)
        if ($this->app->get('config')->get('acl.routes.enabled')) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/acl.php');
        }

        if (Config::uiEnabled()) {
            $this->registerUi();
        }
    }

    /**
     * Register the management UI: its views and its routes, under their own path and middleware.
     */
    protected function registerUi(): void
    {
        $config = $this->app->get('config');

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'acl');

        // The published bundle is hashed here, before the workers fork, so no request reads it.
        $this->app->instance(UiAssets::class, Config::uiFrontend() === Frontend::Bundled ? UiAssets::from(public_path('vendor/acl')) : new UiAssets(''));

        // ResolveAcl comes first: the permission check reads the team and roles it sets.
        Route::middlewareGroup('acl.ui', [
            ...$config->array('acl.ui.middleware'),
            ResolveAcl::class,
            'permission:' . $config->string('acl.ui.permission'),
        ]);

        // @phpstan-ignore hypervel.untypedConfigRead (a domain or null, which leaves the routes on any domain)
        Route::domain($config->get('acl.ui.domain'))
            ->middleware('acl.ui')
            ->prefix($config->string('acl.ui.path'))
            ->name('acl.ui.')
            ->group(__DIR__ . '/../routes/web.php');
    }

    /**
     * Require the framework's teams feature.
     *
     * @throws LogicException
     */
    public function assertTeamsConfigured(): void
    {
        $config = $this->app->get('config');

        if (! $config->boolean('permission.teams')) {
            throw new LogicException('ipsocode/hypervel-acl needs permission.teams set to true.');
        }
    }

    /**
     * Add the global --team, --tenant and --workspace options, the way --env works.
     */
    protected function registerConsoleOptions(): void
    {
        Event::listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
            $event->artisan->getDefinition()->addOption(new InputOption(
                'team',
                null,
                InputOption::VALUE_REQUIRED,
                'The permissions team to run the command as',
            ));

            $event->artisan->getDefinition()->addOption(new InputOption(
                'workspace',
                null,
                InputOption::VALUE_REQUIRED,
                'The workspace to run the command in',
            ));

            $event->artisan->getDefinition()->addOption(new InputOption(
                'tenant',
                null,
                InputOption::VALUE_REQUIRED,
                'The tenant to run the command in; --team implies its own',
            ));
        });

        // BeforeHandle runs inside the command's own coroutine, where Context writes are visible.
        Event::listen(BeforeHandle::class, static function (BeforeHandle $event): void {
            $tenant = $event->input->hasParameterOption('--tenant') ? $event->input->getParameterOption('--tenant', null, true) : null;

            if ($event->input->hasParameterOption('--team')) {
                $team = $event->input->getParameterOption('--team', null, true);

                setPermissionsTeamId($team);

                // The team's tenant is read without the tenant scope, the way ResolveAcl and AccessSync read it.
                $teamTenant = Teams::tenantColumn() === null
                    ? null
                    : Teams::query()->withoutGlobalScope(Teams::TENANT_SCOPE)->whereKey($team)->first()?->tenant();

                if ($tenant !== null && $teamTenant !== null && (string) $tenant !== (string) $teamTenant) {
                    throw new InvalidArgumentException("The team [{$team}] belongs to tenant [{$teamTenant}], not [{$tenant}].");
                }

                $tenant ??= $teamTenant;
            }

            if ($tenant !== null) {
                Tenant::set($tenant);
            }

            if ($event->input->hasParameterOption('--workspace')) {
                Workspace::set($event->input->getParameterOption('--workspace', null, true));
            }
        });
    }

    protected function registerListeners(): void
    {
        $app = $this->app;

        // Before a user is given an org role, it must not reference one the user holds.
        Event::listen(OrgRoleAdding::class, static function (OrgRoleAdding $event) use ($app): void {
            $app->make(EnsureOrgRolesAreUnrelated::class)->handle($event);
        });

        // A change to the permissions of a role changes the role of each team that holds it, or
        // inherits it. The events may fire inside a transaction.
        foreach ([PermissionAttachedEvent::class, PermissionDetachedEvent::class] as $event) {
            Event::listen($event, static function (PermissionAttachedEvent|PermissionDetachedEvent $event) use ($app): void {
                $role = $event->model;

                if ($role instanceof RoleContract && ! Teams::isTeamRole($role)) {
                    DB::afterCommit(static fn () => $app->make(TeamRoles::class)->refreshHolding($role));
                }
            });
        }

        // A deleted role is gone from the teams that held it, whose roles lose its permissions.
        Config::roleModel()::deleting(static function (Model $role) use ($app): void {
            if (Teams::isTeamRole($role)) {
                return;
            }

            $teams = $app->make(TeamRoles::class)->holding($role);

            if ($teams !== []) {
                DB::afterCommit(static fn () => $app->make(TeamRoles::class)->refresh($teams));
            }
        });
    }

    /**
     * Get the files the acl-react tag publishes: the pages and what they share, without the bundle's entry or the tests.
     *
     * @return array<string, string>
     */
    protected function reactPages(): array
    {
        $root = __DIR__ . '/../resources/js';
        $files = [];

        foreach (File::allFiles($root) as $file) {
            $path = $file->getPathname();

            if ($file->getFilename() !== 'app.tsx' && ! str_contains($path, '.test.')) {
                $files[$path] = resource_path('js/pages/acl/' . substr($path, strlen($root) + 1));
            }
        }

        return $files;
    }
}
