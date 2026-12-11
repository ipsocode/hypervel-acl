<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Support\Facades\DB;
use Ipsocode\Acl\Models\AclTeam;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Config;
use Ipsocode\Acl\Support\Teams;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\App\Models\User;
use Workbench\Database\Seeders\AclSeeder;

class PermissionCacheTest extends WorkspaceTestCase
{
    protected const TOKEN = 'hypervel.permission.cache.model.token';

    protected AclWorkspace $north;

    protected AclWorkspace $south;

    protected AclWorkspace $east;

    protected AclTeam $ops;

    protected AclTeam $base;

    protected User $member;

    protected User $bystander;

    protected function setUpInCoroutine(): void
    {
        $corporate = AclWorkspace::create(['name' => 'Corporate']);
        $this->north = AclWorkspace::create(['name' => 'North', 'parent_id' => $corporate->getKey()]);
        $this->south = AclWorkspace::create(['name' => 'South', 'parent_id' => $corporate->getKey()]);
        $this->east = AclWorkspace::create(['name' => 'East', 'parent_id' => $corporate->getKey()]);

        (new AclSeeder)->run();

        $this->base = AclTeam::create(['name' => 'Base']);
        $this->base->syncTeamRoles(['editor']);
        $this->ops = AclTeam::create(['name' => 'Ops']);
        $this->ops->syncTeamRoles(['viewer']);

        [$this->member, $this->bystander] = User::factory()->count(2)->create()->all();
        $this->ops->addUser($this->member, $this->north->getKey());
        $this->ops->addUser($this->bystander, $this->east->getKey());
    }

    #[DataProvider('changes')]
    public function testAChangeLeavesInTheCacheWhatItMay(string $change, bool $assignments, bool $catalog, bool $token): void
    {
        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->east->getKey());
        $this->assertTrue(User::find($this->bystander->id)->can('articles.view'));

        $store = $registrar->getCacheStore();
        $before = ['token' => $store->get(self::TOKEN), 'catalog' => $store->get($registrar->getCacheKey())];

        $this->assertNotNull($before['token']);
        $this->assertNotNull($before['catalog']);

        $this->{'apply' . ucfirst($change)}();

        $this->assertSame($token, $before['token'] === $store->get(self::TOKEN), 'the assignment token');
        $this->assertSame($catalog, $before['catalog'] === $store->get($registrar->getCacheKey()), 'the catalog entry');

        $registrar->setPermissionsTeamId($this->east->getKey());
        DB::flushQueryLog();
        DB::enableQueryLog();
        User::find($this->bystander->id)->can('articles.view');
        $read = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'model_has_roles'));
        DB::disableQueryLog();

        $this->assertSame($assignments, $read === [], 'the other user\'s cached assignments');
    }

    /**
     * @return array<string, array{string, bool, bool, bool}>
     */
    public static function changes(): array
    {
        // The change, whether another user's assignments survive, whether the catalog entry survives, whether the token is unchanged.
        return [
            'adding a user' => ['add', true, true, true],
            'removing a user' => ['remove', true, true, true],
            'moving a user' => ['move', true, true, true],
            'moving a workspace' => ['moveWorkspace', true, true, true],
            'moving a workspace in the tree' => ['moveInTree', true, true, true],
            'renaming a workspace' => ['renameWorkspace', true, true, true],
            'deleting a workspace' => ['deleteWorkspace', true, true, true],
            'renaming a team' => ['renameTeam', true, true, true],
            'syncing a team\'s roles' => ['syncTeamRoles', true, false, true],
            'changing the team a team inherits' => ['inherit', true, false, true],
            'changing the permissions of a held role' => ['rolePermissions', true, false, true],
            'deleting a team' => ['deleteTeam', false, false, false],
        ];
    }

    protected function applyAdd(): void
    {
        $this->ops->addUser(User::factory()->create(), $this->south->getKey());
    }

    protected function applyRemove(): void
    {
        $this->ops->removeUser($this->member);
    }

    protected function applyMove(): void
    {
        $this->ops->moveUser($this->member, $this->north->getKey(), $this->south->getKey());
    }

    protected function applyMoveWorkspace(): void
    {
        Teams::moveWorkspace($this->north->getKey(), $this->south->getKey());
    }

    protected function applyMoveInTree(): void
    {
        $this->north->update(['parent_id' => $this->south->getKey()]);
    }

    protected function applyRenameWorkspace(): void
    {
        $this->north->update(['name' => 'Northern']);
    }

    protected function applyDeleteWorkspace(): void
    {
        $this->north->delete();

        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $this->member->id)->count());
    }

    protected function applyRenameTeam(): void
    {
        $this->ops->update(['name' => 'Operations']);
    }

    protected function applySyncTeamRoles(): void
    {
        $this->ops->syncTeamRoles(['editor']);
    }

    protected function applyInherit(): void
    {
        $this->ops->update([Config::teamsInheritKey() => $this->base->getKey()]);
    }

    protected function applyRolePermissions(): void
    {
        Role::query()->where('name', 'viewer')->whereNull($this->app->make(PermissionRegistrar::class)->teamsKey)->firstOrFail()->givePermissionTo('articles.edit');
    }

    protected function applyDeleteTeam(): void
    {
        $this->ops->delete();
    }

    public function testDeletingAWorkspaceRemovesTheOrgRolesBeneathItAndTheirNextChecksFail(): void
    {
        $branch = AclWorkspace::create(['name' => 'Branch', 'parent_id' => $this->north->getKey()]);
        $deep = User::factory()->create();
        $this->ops->addUser($deep, $branch->getKey());

        $registrar = $this->app->make(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($branch->getKey());
        $this->assertTrue(User::find($deep->id)->can('articles.view'));

        $this->north->delete();

        $this->assertSame(0, DB::table('model_has_roles')->whereIn('model_id', [$this->member->id, $deep->id])->count());
        $registrar->setPermissionsTeamId($branch->getKey());
        $this->assertFalse(User::find($deep->id)->can('articles.view'));
    }
}
