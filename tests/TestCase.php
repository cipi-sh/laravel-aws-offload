<?php

namespace Tests;

use App\Support\Runtime;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Runtime::flush();
        $this->withoutVite();
    }
}
