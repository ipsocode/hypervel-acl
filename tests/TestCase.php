<?php

declare(strict_types=1);

namespace Ipsocode\Acl\Tests;

use Hypervel\Foundation\Testing\RefreshDatabase;

abstract class TestCase extends AclTestCase
{
    use RefreshDatabase;
}
