<?php

namespace Tests;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TestDatabase
{
    public static function configure(): void
    {
        if (getenv('GISTKORA_TEST_POSTGRES_PORT') === false) {
            return;
        }
        $port = filter_var(getenv('GISTKORA_TEST_POSTGRES_PORT'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1024, 'max_range' => 65535],
        ]);
        if ($port === false || ! app()->environment('testing')) {
            throw new RuntimeException('Invalid isolated PostgreSQL configuration.');
        }
        config(['database.connections.auth_testing' => [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => $port,
            'database' => 'gistkora_test',
            'username' => 'gistkora_test',
            'password' => getenv('GISTKORA_TEST_POSTGRES_PASSWORD') ?: '',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'disable',
        ]]);
    }

    public static function verified(string $name): Connection
    {
        $connection = DB::connection($name);
        $postgres = $connection->getDriverName() === 'pgsql';
        $identity = $connection->selectOne($postgres
            ? 'SELECT current_database() AS db_name, current_user AS account'
            : 'SELECT DATABASE() AS db_name, CURRENT_USER() AS account');
        $account = $postgres ? 'gistkora_test' : 'gistkora_test@127.0.0.1';
        if ($identity->db_name !== 'gistkora_test' || $identity->account !== $account
            || $connection->getConfig('host') !== '127.0.0.1') {
            throw new RuntimeException('Unexpected test database identity.');
        }

        return $connection;
    }
}
