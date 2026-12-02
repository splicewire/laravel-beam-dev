<?php

namespace Splicewire\Beam\Dev\Databases;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Create, list, inspect and drop whole databases, engine-aware.
 *
 * Every method takes the name of a configured Laravel connection and works on the SERVER behind it
 * (see {@see ServerConnection}). SQLite is handled as file operations — it has no server, and a
 * scratch SQLite database is a file you create and delete.
 *
 * Nothing in this class decides whether a drop is ALLOWED — that is {@see DropGuard::refuse()}, and
 * no caller may reach `drop()` without asking it first. This class is the mechanism, deliberately
 * dumb: it will drop whatever it is told to, which is exactly why the policy is one auditable object
 * rather than conditions scattered through the engine branches.
 */
class ScratchDatabases
{
    public function __construct(
        private ServerConnection $server,
        private Repository $config,
    ) {}

    /**
     * Whether the server holds a database named exactly $name.
     *
     * By equality, never LIKE: `_` is a LIKE wildcard and nearly every scratch name carries one, so a LIKE lookup
     * of `test_a_b` answered for `test_aXb` too. Then `drop()` reported a database it never touched as dropped,
     * and `create()` reported one it never made as already there. {@see names()} keeps LIKE for `--pattern`.
     */
    public function exists(string $name, string $connection): bool
    {
        if ($this->isSqlite($connection)) {
            return is_file($this->sqlitePath($name));
        }

        $driver = $this->server->driverFor($connection);

        $sql = match ($driver) {
            'pgsql' => 'select 1 as found from pg_database where datname = ?',
            'mysql', 'mariadb' => 'select 1 as found from information_schema.schemata where schema_name = ?',
            default => throw new InvalidArgumentException("Unsupported driver [{$driver}]."),
        };

        return $this->server->for($connection)->select($sql, [$name]) !== [];
    }

    /**
     * @return bool whether the database was created (false = it already existed)
     */
    public function create(string $name, string $connection): bool
    {
        $this->assertIdentifier($name);

        if ($this->exists($name, $connection)) {
            return false;
        }

        if ($this->isSqlite($connection)) {
            $path = $this->sqlitePath($name);
            @mkdir(dirname($path), 0755, true);
            touch($path);

            return true;
        }

        $this->server->for($connection)->statement("CREATE DATABASE {$this->quote($name, $connection)}");

        return true;
    }

    /**
     * Allocate a NEW database only. A collision is never adopted, overwritten or subsequently reaped.
     * SQLite uses exclusive file creation; server DDL deliberately has no IF NOT EXISTS clause.
     */
    public function createExclusive(string $name, string $connection): void
    {
        $this->assertIdentifier($name);

        if ($this->isSqlite($connection)) {
            $path = $this->sqlitePath($name);

            if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0755, true) && ! is_dir(dirname($path))) {
                throw new RuntimeException('Could not create the scratch database directory.');
            }

            $file = @fopen($path, 'x');

            if ($file === false) {
                throw new RuntimeException("Could not exclusively create [{$name}]; an existing path is never adopted.");
            }

            fclose($file);

            return;
        }

        if ($this->server->for($connection)->statement("CREATE DATABASE {$this->quote($name, $connection)}") !== true) {
            throw new RuntimeException("Exclusive CREATE DATABASE [{$name}] did not succeed; no ownership was acquired.");
        }
    }

    /**
     * @return bool whether the database was dropped (false = it did not exist)
     */
    public function drop(string $name, string $connection): bool
    {
        $this->isSqlite($connection) ? $this->assertIdentifier($name) : $this->assertDroppableIdentifier($name);

        if (! $this->exists($name, $connection)) {
            return false;
        }

        if ($this->isSqlite($connection)) {
            $path = $this->sqlitePath($name);

            // Reporting "it did not exist" for a file that exists and would not delete is the same
            // lie in miniature — the caller believes it was reaped and it is still there.
            if (! @unlink($path)) {
                throw new RuntimeException("Failed to delete SQLite database file [{$path}].");
            }

            return true;
        }

        // The grammar's own wrapper, not interpolation: a hyphenated name is only valid quoted.
        $server = $this->server->for($connection);
        $server->statement('DROP DATABASE IF EXISTS '.$server->getQueryGrammar()->wrap($name));

        return true;
    }

    /**
     * Disconnect every connection THIS process holds open on $name, and wait until the server has let
     * those sessions go.
     *
     * Only for `drop-db --own-scratch`: a host whose configured database is the target may have
     * connected to it while booting, and that session would otherwise count as a live one (and make
     * the server refuse the DROP). Postgres removes a backend from pg_stat_activity shortly AFTER the
     * client hangs up, so on pgsql the backend pids are read first and the wait lasts until they are
     * gone (at most ~5s; a session still there then is counted, and refuses, as any other would). A
     * persistent PDO never closes and so refuses the same way. Nothing here decides whether the drop
     * is allowed; that is still {@see DropGuard::refuse()}, asked afterwards.
     */
    public function releaseLocalHandles(string $name, string $connection): void
    {
        $db = app('db');
        $pids = [];

        foreach ($db->getConnections() as $alias => $open) {
            if ($open->getDatabaseName() !== $name || str_starts_with((string) $alias, 'beam-dev-server:')) {
                continue;
            }

            if ($open->getDriverName() === 'pgsql') {
                try {
                    $pids[] = (int) ((array) $open->selectOne('select pg_backend_pid() as pid'))['pid'];
                } catch (Throwable) {
                    // Not connected (or already gone): nothing to wait for.
                }
            }

            $db->purge((string) $alias);
        }

        $pids = array_values(array_filter($pids));

        if ($pids === [] || $this->server->driverFor($connection) !== 'pgsql') {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($pids), '?'));
        $server = $this->server->for($connection);

        for ($i = 0; $i < 50; $i++) {
            $row = (array) $server
                ->selectOne("select count(*) as total from pg_stat_activity where pid in ({$placeholders})", $pids);

            if ((int) ($row['total'] ?? 0) === 0) {
                return;
            }

            usleep(100_000);
        }
    }

    /**
     * Database names on the server, optionally filtered by a SQL LIKE pattern (`test\_%`).
     *
     * @return list<string>
     */
    public function names(string $connection, ?string $like = null): array
    {
        if ($this->isSqlite($connection)) {
            return $this->sqliteNames($connection, $like);
        }

        $driver = $this->server->driverFor($connection);

        [$sql, $bindings] = match ($driver) {
            'pgsql' => [
                'select datname as name from pg_database where datistemplate = false'
                .($like === null ? '' : ' and datname like ?').' order by name',
                $like === null ? [] : [$like],
            ],
            'mysql', 'mariadb' => [
                'select schema_name as name from information_schema.schemata'
                .($like === null ? '' : ' where schema_name like ?').' order by name',
                $like === null ? [] : [$like],
            ],
            default => throw new InvalidArgumentException("Unsupported driver [{$driver}]."),
        };

        return array_map(
            static fn ($row) => (string) ((array) $row)['name'],
            $this->server->for($connection)->select($sql, $bindings),
        );
    }

    /**
     * How many sessions are currently connected to $name.
     *
     * This is the sibling-session guard. Two agents (or an agent and a human) running suites at the
     * same time each hold their own scratch database, and dropping one that another process is
     * mid-run on takes down that run with errors that look exactly like real test failures. A
     * non-zero count here is a refusal, not a warning.
     *
     * On PostgreSQL only client backends count. The server lists its own background workers in
     * pg_stat_activity too, and an autovacuum worker on the database it is vacuuming carries that
     * datname; it is nobody's run, and counting it refused a drop after a green suite (launch 194).
     */
    public function activeConnections(string $name, string $connection): int
    {
        if ($this->isSqlite($connection)) {
            return 0; // No server, no sessions to count. A file in use is the OS's problem.
        }

        $driver = $this->server->driverFor($connection);

        [$sql, $bindings] = match ($driver) {
            'pgsql' => ['select count(*) as total from pg_stat_activity where datname = ? and backend_type = ? and pid <> pg_backend_pid()', [$name, 'client backend']],
            'mysql', 'mariadb' => ['select count(*) as total from information_schema.processlist where db = ? and id <> connection_id()', [$name]],
            default => throw new InvalidArgumentException("Unsupported driver [{$driver}]."),
        };

        $row = (array) $this->server->for($connection)->selectOne($sql, $bindings);

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Run one or more SQL files against $name — the provisioning hook.
     *
     * Extensions, roles and anything else a schema assumes exists BEFORE the first migration runs.
     * The failure this exists to prevent is quiet and expensive: a bare CREATE DATABASE looks fine,
     * then the first migration that needs `citext` or `vector` dies with an error about the
     * extension rather than about the missing provisioning step.
     *
     * Two execution modes, and the difference is about WHOSE file it is.
     *
     * A project that declared its own init SQL gets the file executed whole, in one call, and any
     * failure throws — it declared the requirement, so a database that does not meet it is not a
     * database it asked for. That is also the only safe way to run arbitrary SQL: the statement
     * splitter here cannot see a dollar-quoted function body.
     *
     * `$tolerant` is for the file THIS package ships as its default, which is five `CREATE EXTENSION`
     * lines and nothing else. There the caller declared nothing, so a server without `vector` is not
     * necessarily a server that needed it — the right answer is to provision everything available,
     * report precisely what could not be provisioned, and let the caller decide. Failures come back
     * rather than throwing, one entry per statement.
     *
     * @param  list<string>  $paths
     * @return list<array{statement: string, error: string}> empty unless $tolerant
     */
    public function runSqlFiles(string $name, string $connection, array $paths, bool $tolerant = false): array
    {
        if ($paths === []) {
            return [];
        }

        $target = $this->targetConnection($name, $connection);
        $failures = [];

        foreach ($paths as $path) {
            if (! is_file($path)) {
                throw new RuntimeException("Init SQL file [{$path}] does not exist.");
            }

            $sql = (string) file_get_contents($path);

            if (! $tolerant) {
                $target->unprepared($sql);

                continue;
            }

            foreach (ProvisioningSql::statements($sql) as $statement) {
                try {
                    $target->unprepared($statement);
                } catch (Throwable $e) {
                    $failures[] = ['statement' => $statement, 'error' => $e->getMessage()];
                }
            }
        }

        return $failures;
    }

    /**
     * Prove the database is there before anything reports that it is.
     *
     * `create()` returning true says a statement was issued, not that a database resulted — and on
     * the SQLite path it can succeed against a directory nothing will ever read. This opens a
     * connection pointed AT the scratch database and runs a trivial query, which is the only claim
     * worth printing: a suite can reach it. Cheap, engine-agnostic, and it is what turns a silent
     * no-op into a loud failure.
     *
     * @throws RuntimeException when the database cannot be reached
     */
    public function assertReachable(string $name, string $connection): void
    {
        $derived = null;

        try {
            $target = $this->targetConnection($name, $connection);
            $derived = $target->getName();
            $target->select('select 1');
        } catch (Throwable $e) {
            throw new RuntimeException(
                "Database [{$name}] on connection [{$connection}] is not reachable after creating it: "
                .$e->getMessage(),
                previous: $e,
            );
        } finally {
            // Don't leave a handle open on a database the caller is about to hand to a test run (or,
            // on the SQLite path, to drop).
            if ($derived !== null) {
                app('db')->purge($derived);
            }
        }
    }

    /**
     * The value an env var must carry for a run to land on $name.
     *
     * On a server engine that is the name. On SQLite it is a PATH, and emitting the bare name there
     * silently points the run at a file that does not exist — the same no-isolation failure one
     * layer down from the one this class guards against.
     */
    public function targetValue(string $name, string $connection): string
    {
        return $this->isSqlite($connection)
            ? $this->sqlitePath($name)
            : $name;
    }

    /**
     * A connection pointed AT the scratch database itself, for provisioning inside it.
     */
    public function targetConnection(string $name, string $connection): Connection
    {
        $config = (array) $this->config->get("database.connections.{$connection}");
        $derived = "beam-dev-target:{$connection}:{$name}";

        $this->config->set("database.connections.{$derived}", array_merge($config, [
            'database' => $this->targetValue($name, $connection),
        ]));

        app('db')->purge($derived);

        return app('db')->connection($derived);
    }

    public function isSqlite(string $connection): bool
    {
        return $this->server->driverFor($connection) === 'sqlite';
    }

    private function sqlitePath(string $name): string
    {
        return rtrim($this->sqliteDirectory(), '/')."/{$name}.sqlite";
    }

    /**
     * Where SQLite scratch files live — deliberately NOT next to the connection's own database.
     *
     * The old rule was `dirname($configured)`, which put scratch files wherever the project keeps its
     * real one. Two things were wrong with that, one fatal and one merely rude. `dirname(':memory:')`
     * is `.`, so under a package testbench harness a "scratch database" was a file dropped in
     * whatever directory the command was run from — that is where the stray `test_k2uauqv7.sqlite`
     * in tower's repo root came from, and {@see IsolationGuard} now refuses that connection outright.
     * The rude half survives the guard: on a project with a genuine `database/database.sqlite`, every
     * isolated run littered a tracked directory of someone else's repo.
     *
     * So scratch goes to the system temp directory, under a segment derived from the project root.
     * Three properties, and each one is load-bearing:
     *
     * - **Outside the repo.** Nothing this tool makes should ever show up in a consumer's
     *   `git status`.
     * - **Project-scoped**, so a `--all` sweep here cannot reach a different project's scratch files.
     * - **Stable across processes**, because create and drop are separate invocations. This is the
     *   one place the estate's pid-keying rule is deliberately not applied to the DIRECTORY: a
     *   pid-keyed directory would be unreachable by the drop that has to reap it. The SESSION key
     *   lives in the file NAME instead — `test_<random>` — which is what actually prevents two
     *   concurrent runs from sharing a database.
     *
     * `config('beam.dev.sqlite_dir')` overrides it outright, which is how this package's own harness
     * keeps every test's files inside its own pid-keyed directory.
     */
    private function sqliteDirectory(): string
    {
        $configured = (string) $this->config->get('beam.dev.sqlite_dir', '');

        if ($configured !== '') {
            return $configured;
        }

        return sys_get_temp_dir().'/beam-dev-sqlite/'.substr(sha1(base_path()), 0, 12);
    }

    /**
     * @return list<string>
     */
    private function sqliteNames(string $connection, ?string $like): array
    {
        $dir = $this->sqliteDirectory();
        $names = [];

        foreach (glob(rtrim($dir, '/').'/*.sqlite') ?: [] as $file) {
            $name = basename($file, '.sqlite');

            // Translate the SQL LIKE the other drivers take into the equivalent match, so callers
            // don't need to know which engine they're on.
            if ($like === null || Str::is(str_replace(['\_', '%'], ['_', '*'], $like), $name)) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Database names are interpolated into DDL — they cannot be bound as parameters. So the name is
     * constrained to an identifier charset rather than escaped: anything that could carry a quote or
     * a statement terminator is rejected outright before it reaches a query.
     */
    private function assertIdentifier(string $name): void
    {
        if (! preg_match('/^[A-Za-z0-9_]{1,63}$/', $name)) {
            throw new InvalidArgumentException(
                "Refusing to operate on database name [{$name}]: names must be 1-63 characters of "
                .'[A-Za-z0-9_] only. Database names cannot be parameter-bound, so anything outside that '
                .'charset is rejected rather than escaped.'
            );
        }
    }

    /**
     * The name a DROP may take on a server engine: the create charset plus a hyphen after the first character, because
     * a test run's tenant delete can leave `tenant<slug>-<token>` behind and drop-db must be able to reap it. The charset
     * still excludes every quote, space, dot, slash and terminator, and the DROP wraps the name with the grammar's own
     * identifier quoting, so the hyphen never reaches the server unquoted. Creation keeps the strict charset.
     */
    private function assertDroppableIdentifier(string $name): void
    {
        if (! preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,62}$/', $name)) {
            throw new InvalidArgumentException(
                "Refusing to operate on database name [{$name}]: a dropped name must be 1-63 characters of "
                .'[A-Za-z0-9_-], not starting with a hyphen. Database names cannot be parameter-bound, so anything '
                .'outside that charset is rejected rather than escaped.'
            );
        }
    }

    private function quote(string $name, string $connection): string
    {
        return match ($this->server->driverFor($connection)) {
            'mysql', 'mariadb' => "`{$name}`",
            default => "\"{$name}\"",
        };
    }
}
