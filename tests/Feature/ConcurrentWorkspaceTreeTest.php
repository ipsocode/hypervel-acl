<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests\Feature;

use Ipsocode\Acl\Models\AclWorkspace;
use Ipsocode\Acl\Support\Workspaces;
use Ipsocode\Acl\Tests\ConcurrentWorkspaceTestCase;

use function Hypervel\Coroutine\parallel;

class ConcurrentWorkspaceTreeTest extends ConcurrentWorkspaceTestCase
{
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

    public function testTwoFirstRequestsOfATenantEndWithOneRoot(): void
    {
        $keys = parallel([
            function (): int|string {
                usleep(1000);

                return Workspaces::topKey();
            },
            function (): int|string {
                usleep(1000);

                return Workspaces::topKey();
            },
        ]);

        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame(1, AclWorkspace::query()->count());
    }
}
