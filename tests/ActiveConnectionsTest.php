<?php

namespace Splicewire\Beam\Dev\Tests;

use Illuminate\Database\Connection;
use Splicewire\Beam\Dev\Databases\ScratchDatabases;
use Splicewire\Beam\Dev\Databases\ServerConnection;

/**
 * The sibling-session count is a refusal, so it must count only sessions that are somebody's run.
 * PostgreSQL lists its own background workers (an autovacuum worker on a database it is vacuuming)
 * in pg_stat_activity with that datname; counting them refused a drop after a green suite
 * (launch 194, tower full suite 23ea7c87: rc 1 from cleanup only).
 */
class ActiveConnectionsTest extends TestCase
{
    public function test_pgsql_counts_client_backends_only_so_an_autovacuum_worker_does_not_refuse_a_drop(): void
    {
        $target = $this->sessions([
            ['datname' => 'test_scratch', 'backend_type' => 'autovacuum worker'],
        ]);
        $databases = new ScratchDatabases($this->server($target, 'pgsql'), config());

        $this->assertSame(0, $databases->activeConnections('test_scratch', 'scratch'));

        $target->rows[] = ['datname' => 'test_scratch', 'backend_type' => 'client backend'];
        $target->rows[] = ['datname' => 'test_other', 'backend_type' => 'client backend'];

        $this->assertSame(1, $databases->activeConnections('test_scratch', 'scratch'), 'A sibling client session still refuses.');
    }

    private function sessions(array $rows): Connection
    {
        // Evaluates the count the way pg_stat_activity would, from the query's own filters: datname
        // always, backend_type only when the query asks for it.
        $target = new class(null) extends Connection
        {
            public array $rows = [];

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $name = $bindings[0] ?? null;
                $type = null;

                if (preg_match('/backend_type\s*=\s*\?/', $query) === 1) {
                    $type = $bindings[1] ?? null;
                } elseif (preg_match("/backend_type\s*=\s*'([^']+)'/", $query, $m) === 1) {
                    $type = $m[1];
                }

                $total = count(array_filter(
                    $this->rows,
                    static fn (array $row) => $row['datname'] === $name && ($type === null || $row['backend_type'] === $type),
                ));

                return (object) ['total' => $total];
            }
        };
        $target->rows = $rows;

        return $target;
    }

    private function server(Connection $target, string $driver): ServerConnection
    {
        $server = new class($this->app['db'], config()) extends ServerConnection
        {
            public Connection $target;

            public string $driver;

            public function for(string $connection): Connection
            {
                return $this->target;
            }

            public function driverFor(string $connection): ?string
            {
                return $this->driver;
            }
        };
        $server->target = $target;
        $server->driver = $driver;

        return $server;
    }
}
