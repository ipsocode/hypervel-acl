<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Permission\Models\Role;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\KeyType;
use Ipsocode\Acl\Support\Teams;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * The roles each team holds itself: a row per team and role. A team's own role carries the
     * permissions of these and of the roles of the teams it inherits.
     */
    public function up(): void
    {
        $teamModel = Teams::model();
        $roleModel = Config::roleModel();
        /** @var Role $role */
        $role = new $roleModel;
        $team = new $teamModel;
        $pivotTeam = Teams::TEAM_ROLE_TEAM;
        $pivotRole = Teams::TEAM_ROLE_ROLE;

        Schema::create(Teams::TEAM_ROLE_TABLE, function (Blueprint $table) use ($teamModel, $team, $role, $roleModel, $pivotTeam, $pivotRole): void {
            (Teams::usesPackageModel() ? KeyType::forMigration() : KeyType::fromModel($teamModel))->reference($table, $pivotTeam);
            KeyType::fromModel($roleModel)->reference($table, $pivotRole);

            $table->foreign($pivotTeam)
                ->references($team->getKeyName())
                ->on($team->getTable())
                ->cascadeOnDelete();

            $table->foreign($pivotRole)
                ->references($role->getKeyName())
                ->on($role->getTable())
                ->cascadeOnDelete();

            $table->primary([$pivotTeam, $pivotRole], Teams::TEAM_ROLE_TABLE . '_team_role_primary');

            // Taking a role away from the teams that hold it looks them up by role.
            $table->index($pivotRole);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(Teams::TEAM_ROLE_TABLE);
    }
};
