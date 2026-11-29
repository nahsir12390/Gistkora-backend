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
        $this->assertNotEmpty(config('database.connections.auth_testing.password'), 'Provision the isolated test database first.');
        $connection = DB::connection('auth_testing');
        $identity = $connection->selectOne('SELECT DATABASE() AS db_name, CURRENT_USER() AS account');
        $this->assertSame('gistkora_test', $identity->db_name);
        $this->assertSame('gistkora_test@127.0.0.1', $identity->account);
        DB::setDefaultConnection('auth_testing');
        $connection->beginTransaction();
        $this->beforeApplicationDestroyed(fn () => $connection->rollBack());
    }
}
