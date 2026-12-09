<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Tests\WorkspaceTestCase;
use Ipsocode\Acl\Workspaces\Reach;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function Hypervel\Coroutine\parallel;

class WorkspaceTreeTest extends WorkspaceTestCase
{
    /**
     * Create a chain of workspaces, each beneath the one before, and return the last.
     */
    protected function chain(int $depth): AclWorkspace
    {
        $node = AclWorkspace::create(['name' => 'Level 0']);

        foreach (range(1, $depth - 1) as $level) {
            $node = AclWorkspace::create(['name' => "Level {$level}", 'parent_id' => $node->id]);
        }

        return $node;
    }

    /**
     * Run the callback and return the queries it ran on the workspace table.
     *
     * @return list<string>
     */
    protected function workspaceQueries(callable $callback): array
    {
        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'acl_workspaces')) {
                $queries[] = $query->sql;
            }
        });

        $callback();

        return $queries;
    }

    public function testReadingAncestorsAndDescendantsTakesOneQueryHoweverDeepTheTree(): void
    {
        $reach = $this->app->make(Reach::class);

        foreach ([2, 8] as $depth) {
            $leaf = $this->chain($depth);
            $top = AclWorkspace::query()->where('name', 'Level 0')->orderByDesc('id')->firstOrFail();

            $this->assertCount(1, $this->workspaceQueries(fn () => $reach->ancestorsOf($leaf->id)));
            $this->assertCount($depth, $reach->ancestorsOf($leaf->id));
            $this->assertCount(1, $this->workspaceQueries(fn () => $reach->beneath($top->id)));
            $this->assertCount($depth, $reach->beneath($top->id));
        }
    }

    public function testAMoveBeneathADescendantIsRefusedAndADeleteRemovesTheSubtree(): void
    {
        $leaf = $this->chain(3);
        $top = AclWorkspace::query()->where('name', 'Level 0')->firstOrFail();

        $top->parent_id = $leaf->id;

        $this->assertThrows(fn () => $top->save(), LogicException::class);

        $top->refresh()->delete();

        $this->assertSame(0, AclWorkspace::query()->count());
    }

    public function testConcurrentCreationsUnderOneParentLeaveAHealthyTree(): void
    {
        $parent = AclWorkspace::create(['name' => 'Parent']);

        parallel(array_map(fn (int $number) => function () use ($parent, $number): void {
            AclWorkspace::create(['name' => "Child {$number}", 'parent_id' => $parent->id]);
            usleep(1000);
        }, range(1, 4)));

        $this->assertSame(0, AclWorkspace::countErrors()['wrong_parent'] + AclWorkspace::getTotalErrors());
        $this->assertSame(4, $parent->children()->count());
    }

    public function testASaveInsideAnotherSaveOfTheTreeDoesNotWaitForItsLock(): void
    {
        AclWorkspace::saved(function (AclWorkspace $workspace): void {
            if ($workspace->name === 'Parent') {
                AclWorkspace::create(['name' => 'Made while saving', 'parent_id' => $workspace->id]);
            }
        });

        $parent = AclWorkspace::create(['name' => 'Parent']);

        $this->assertSame(1, $parent->children()->count());
        $this->assertSame(0, AclWorkspace::getTotalErrors());
    }

    #[DataProvider('keyTypes')]
    public function testTheMigrationBuildsTheNestedSetForEveryKeyType(string $keyType): void
    {
        config(['acl.key_type' => $keyType]);

        Schema::dropIfExists('acl_workspaces');
        (require __DIR__ . '/../../database/migrations/2026_10_29_000004_create_acl_workspaces_table.php')->up();

        foreach (['_lft', '_rgt', 'depth', 'parent_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('acl_workspaces', $column));
        }

        $this->assertSame($keyType === 'id' ? 'integer' : 'varchar', Schema::getColumnType('acl_workspaces', 'parent_id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keyTypes(): array
    {
        return ['id' => ['id'], 'uuid' => ['uuid'], 'ulid' => ['ulid']];
    }

    public function testStatusNamesAWorkspaceTableWithoutTheNestedSetColumns(): void
    {
        Schema::dropIfExists('acl_workspaces');
        Schema::create('acl_workspaces', fn (Blueprint $table) => $table->id() && $table->string('name'));

        $this->artisan('acl:status')->expectsOutputToContain('add_workspace_nested_set')->assertExitCode(1);
    }

    public function testAStatusReportNamesABrokenTreeAndFixTreeClearsIt(): void
    {
        $leaf = $this->chain(3);

        // A bound the tree does not account for, as a raw write leaves it.
        DB::table('acl_workspaces')->where('id', $leaf->id)->update(['_rgt' => 999]);

        $this->artisan('acl:status')->expectsOutputToContain('repair it with fixTree()')->assertExitCode(1);

        AclWorkspace::fixTree();

        $this->artisan('acl:status')->assertExitCode(0);
    }
}
