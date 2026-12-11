<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Console\Concerns;

use Hypervel\Support\Facades\File;
use Ipsocode\Acl\Console\StatusSection;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Support\Workspaces;
use SplFileInfo;

trait FindsTeamMigrations
{
    /**
     * Get the stubs to copy.
     *
     * @return list<string>
     */
    protected function teamStubs(): array
    {
        return array_keys($this->teamStubSections());
    }

    /**
     * Get the stubs to copy with the section of the status report each belongs to: the inheritance
     * column and the team role table for the application's own team table, and, with acl.tenant on,
     * the partitioned permission tables, and the tenant column for the application's own team table, and, with
     * acl.workspace on, for the application's own workspace model, its parent, bounds and depth columns.
     *
     * The package's team, team role and workspace tables are migrations the package loads itself.
     *
     * @return array<string, StatusSection>
     */
    protected function teamStubSections(): array
    {
        return [
            ...(Teams::usesPackageModel() ? [] : ['add_team_inheritance' => StatusSection::General, 'create_acl_team_role_table' => StatusSection::General]),
            ...(Teams::tenantColumn() !== null ? ['add_tenant_partition' => StatusSection::Tenant, ...(Teams::usesPackageModel() ? [] : ['add_tenant_column' => StatusSection::Tenant])] : []),
            ...(Workspaces::enabled() && Workspaces::model() !== null && ! Workspaces::usesPackageModel() ? ['add_workspace_nested_set' => StatusSection::Workspace] : []),
        ];
    }

    /**
     * Get the names of the migrations already generated for a stub.
     *
     * @return array<int, string>
     */
    protected function alreadyExistingMigrations(string $stub): array
    {
        return collect($this->migrationNames())
            ->filter(fn (string $name) => preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_' . $stub . '\.php$/', $name) === 1)
            ->values()
            ->all();
    }

    /**
     * Get the file names in the application's migrations directory.
     *
     * @return array<int, string>
     */
    protected function migrationNames(): array
    {
        return array_map(fn (SplFileInfo $file) => $file->getFilename(), File::files(database_path('migrations')));
    }
}
