<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\Models\Role;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Tests\TestCase;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class SeederWithoutTeamsTest extends TestCase
{
    public function testTheSeederTeamsAndOrgRolesWorkAgainstTablesWithoutATeamColumn(): void
    {
        $this->assertFalse(Schema::hasColumn('roles', 'team_id'));
        $this->assertFalse(Schema::hasColumn('model_has_roles', 'team_id'));

        (new AclSeeder)->run();
        (new AclSeeder)->run();

        $this->assertSame(5, Role::query()->count());

        $ops = AclTeam::create(['name' => 'Ops']);
        $ops->syncTeamRoles(['editor']);
        $user = User::factory()->create();
        $ops->addUser($user);

        $this->nextRequest($user);

        $this->assertNull(getPermissionsTeamId());
        $this->assertSame(['editor'], $this->rolesOf($user, $ops));

        $ops->removeUser($user);

        $this->assertSame([], $this->rolesOf($user, $ops));
    }
}
