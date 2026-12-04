<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

abstract class IsolatedDatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue($this->app->environment('testing'));
        $this->assertSame('none', config('database.default'));
        TestDatabase::configure();
        $this->assertNotEmpty(config('database.connections.auth_testing.password'), 'Provision the isolated test database first.');
        $connection = TestDatabase::verified('auth_testing');
        DB::setDefaultConnection('auth_testing');
        $connection->beginTransaction();
        $this->beforeApplicationDestroyed(fn () => $connection->rollBack());
    }
}
