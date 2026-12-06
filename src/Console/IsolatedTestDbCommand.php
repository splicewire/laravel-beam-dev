<?php

namespace Splicewire\Beam\Dev\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Splicewire\Beam\Dev\Databases\DropGuard;
use Splicewire\Beam\Dev\Databases\IsolationGuard;
use Splicewire\Beam\Dev\Databases\ProvisioningSql;
use Splicewire\Beam\Dev\Databases\ScratchDatabases;
use Splicewire\Beam\Dev\Databases\ServerConnection;
use Splicewire\Beam\Dev\Databases\SuiteHarness;
use Throwable;

/**
 * Provision a scratch database nobody else is using, and print the env that points a test run at it.
 *
 * The problem this exists to delete: two test runs sharing one database wreck each other. A schema
 * rebuild, a `RefreshDatabase`, a truncate or a terminated connection in one run yanks the database
 * out from under the other mid-suite, and the failures that produces — vanished rows, phantom unique
 * collisions, a rollback that cannot reach the server — read exactly like real regressions. Hours go
 * into chasing a code bug that was never there.
 *
 * The fix is per-session isolation, and the only reason it usually isn't done is that doing it by
 * hand is fiddly: derive a name, create the database, run whatever SQL the schema assumes has
 * already run, and remember which env var the test runner actually reads. This command does all
 * four, idempotently.
 *
 * **Provisioning happens by default** (changed 2026-08-30). Extensions (`vector`, `uuid-ossp`,
 * `citext`, `pg_trgm`, `fuzzystrmatch`) come from this package's own
 * `database/init/extensions.sql` unless the project declares its own files in
 * `config('beam.dev.init')` or passes `--init`. `--no-init`, or `'init' => []`, opts out.
 *
 * It used to default to an empty list, on the reasoning that a tool should not guess a project's
 * schema requirements. The measurement that overturned it: `splicewire/tower`'s suite against a bare
 * scratch database reads `Tests: 465 failed, 412 passed`, and every one of the 465 is
 * `type "vector" does not exist`. Provisioned, the same commit reads 10 failures. A tool whose
 * default output is a database that manufactures 465 false regressions is not being conservative —
 * it is producing this estate's signature defect, an instrument that misleads rather than errors, and
 * the line it printed saying the database was bare did not stop that from happening twice.
 *
 * The default file is run STATEMENT BY STATEMENT and tolerantly: an extension the server does not
 * have is named, with what to install, and everything else is still provisioned. A project's own
 * declared files are run whole and a failure is fatal — it declared a requirement, so a database that
 * cannot meet it is not the database it asked for.
 *
 * Three honesty rules it holds, all of them repairs of a measured defect (2026-08-27):
 *
 * - It refuses a connection it cannot isolate on — see {@see IsolationGuard}.
 * - It never reports a database it has not just proved reachable. `create()` returning true means a
 *   statement was issued, not that a suite can connect; those are different claims and only the
 *   second one is worth printing.
 * - It reads the project's test harness rather than assuming the running config describes it — see
 *   {@see SuiteHarness}. Under a package testbench the two are routinely different objects, and the
 *   command used to print an env line for a variable the suite never reads.
 */
class IsolatedTestDbCommand extends Command
{
    protected $signature = 'splicewire:beam:dev:isolated-test-db
        {--connection= : Connection whose host/credentials to borrow (default: the app default)}
        {--name= : Database name to use instead of a slug (the scratch prefix is added when absent)}
        {--slug= : Suffix appended to the prefix (default: <seat>_<rig>_<worktree hash> from OPENRIG_SESSION_NAME and this checkout, so every run of this seat in this worktree REUSES one database)}
        {--init=* : SQL file(s) to run inside the new database before anything migrates}
        {--no-init : Skip provisioning entirely and leave the database bare}
        {--var=* : Extra env var names to emit pointing at the database, beyond config}
        {--any-driver : Proceed even though the project\'s test harness pins a different driver}
        {--drop-existing : Drop and recreate if it already exists}';

    protected $description = 'Create a session-scoped scratch database, provision the Postgres extensions a suite assumes, verify it is reachable, and print the env that targets it';

    public function handle(
        ScratchDatabases $databases,
        ServerConnection $server,
        IsolationGuard $isolation,
        SuiteHarness $harness,
    ): int {
        $connection = (string) ($this->option('connection') ?: config('database.default'));
        $name = $this->resolveName();

        if ($reason = $isolation->refuse($connection)) {
            $this->components->error($reason);

            return self::FAILURE;
        }

        if (! $this->option('any-driver') && $reason = $harness->refuse($connection, $server->driverFor($connection))) {
            $this->components->error($reason);

            return self::FAILURE;
        }

        // Both of these are answered BEFORE anything is created, because both of their answers are
        // "do not create anything". Manufacturing a database and then explaining that the suite will
        // not use it leaves a real database on a real server for someone else to wonder about.
        if ($reason = $harness->alreadyIsolated()) {
            $this->components->info($reason);

            return self::SUCCESS;
        }

        // DB_CONNECTION selects the configured connection; it does not carry the scratch database name.
        // Refuse before provisioning if PHPUnit will force a different selector over the shell value.
        if ($reason = $harness->refusePinnedEnv(['DB_CONNECTION'], $connection)) {
            $this->components->error($reason);

            return self::FAILURE;
        }

        $vars = array_values(array_diff(
            $harness->targetEnvVars(array_map('strval', (array) $this->option('var'))),
            ['DB_CONNECTION'],
        ));

        if ($reason = $harness->refusePinnedEnv($vars, $databases->targetValue($name, $connection))) {
            $this->components->error($reason);

            return self::FAILURE;
        }

        try {
            if ($this->option('drop-existing') && $databases->exists($name, $connection)) {
                $databases->drop($name, $connection);
                $this->line("Dropped existing <comment>{$name}</comment>.");
            }

            $created = $databases->create($name, $connection);

            // Prove it before announcing it. Reporting off create()'s return value is what let this
            // command print "Created test_k2uauqv7" for a database that never existed.
            $databases->assertReachable($name, $connection);

            $this->line($created
                ? "Created <info>{$name}</info> on connection <comment>{$connection}</comment>."
                : "Reusing existing <info>{$name}</info> on connection <comment>{$connection}</comment>.");

            [$init, $defaulted] = $this->initFiles($harness, $server->driverFor($connection));

            if ($init !== []) {
                $failures = $databases->runSqlFiles($name, $connection, $init, tolerant: $defaulted);

                $this->line('Provisioned: '.implode(', ', array_map(basename(...), $init))
                    .($defaulted ? ' <comment>(this package\'s default — set config(\'beam.dev.init\') to declare your own)</comment>' : ''));

                $this->reportProvisioningFailures($failures);
            } else {
                // Say what was NOT done, so nobody infers extensions from the word "Created".
                $this->line('<comment>No provisioning SQL — the database is bare.</comment> '
                    .'A suite whose schema needs an extension will fail in bulk on the first migration '
                    .'that needs it, and the failures will name the migration rather than this. '
                    .'Extensions come from <comment>config(\'beam.dev.init\')</comment> (null = this package\'s '
                    .'canonical list) or <comment>--init</comment>.');
            }
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->emitEnv(
            $harness,
            $vars,
            $databases->targetValue($name, $connection),
            $name,
            $connection,
            $server->databaseFor($connection),
        );

        return self::SUCCESS;
    }

    private function resolveName(): string
    {
        $prefix = (string) config('beam.dev.prefix', 'test_');

        if ($explicit = $this->option('name')) {
            $explicit = (string) $explicit;

            return str_starts_with($explicit, $prefix) ? $explicit : $prefix.$explicit;
        }

        $slug = (string) ($this->option('slug') ?: $this->defaultSlug());

        return $prefix.preg_replace('/[^A-Za-z0-9_]/', '_', $slug);
    }

    /**
     * The default is REUSE: one long-lived scratch database per seat AND worktree, never a fresh random one per run.
     * Per-run create/migrate/drop churn rewrote ~35k files in the Postgres data directory every few minutes on
     * 2026-10-06 and held the Mac's load at 60-170 for a day (ecosystem docs/agents/traps/running-a-suite.md).
     *
     * The identity is `<seat>_<rig>_<sha256(realpath(cwd))[:8]>` (outside a rig, `<checkout>_norig_<hash>`), so two
     * worktrees of one seat, or one seat name in two rigs, never share a database. It is the SAME derivation as the
     * launch rig's `rigs/launch/bin/test-full` (`seatDb()`), so the runner finds the database this command made.
     */
    private function defaultSlug(): string
    {
        $session = (string) getenv('OPENRIG_SESSION_NAME');
        $cwd = realpath((string) getcwd()) ?: (string) getcwd();
        [$seat, $rig] = $session !== '' ? array_pad(explode('@', $session, 2), 2, '') : [basename($cwd), 'norig'];
        $clean = static fn (string $s): string => strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $s), '_'));
        $tail = '_'.$clean($rig !== '' ? $rig : 'norig').'_'.substr(hash('sha256', $cwd), 0, 8);

        return substr($clean($seat), 0, 63 - 5 - strlen($tail)).$tail;
    }

    /**
     * Resolve the provisioning SQL, and fail on a missing file in terms the caller can act on.
     *
     * ⚠️ The obvious version of this error is unreadable, and it took a probe to see why. Laravel
     * renders `$this->components->error()` through `EnsureRelativePaths`, which strips `base_path()`
     * off any path in the message — and under testbench `base_path()` is the vendored skeleton, which
     * is exactly where an unresolved relative path lands. So a message carrying the resolved absolute
     * path renders as the RELATIVE path the caller typed, and reads as "the tool ignored where I told
     * it to look" when the tool had in fact looked in two places and said neither. The roots are
     * named here for that reason: at least one of them is outside `base_path()` and survives the
     * mutator intact.
     *
     * `null` is not `[]` here, and the whole default rests on the difference. `[]` is a project
     * saying "bare, deliberately"; `null` is a project that has said nothing, and what it gets is
     * this package's canonical extension list rather than a database that will manufacture hundreds
     * of failures naming a migration. A published `config/beam/dev.php` predating 2026-08-30 carries
     * the old literal `[]` and therefore keeps its bare database — that is the correct reading of an
     * explicit value, and the reason this note exists.
     *
     * @return array{0: list<string>, 1: bool} the resolved paths, and whether they are the default
     */
    private function initFiles(SuiteHarness $harness, ?string $driver): array
    {
        if ($this->option('no-init')) {
            return [[], false];
        }

        $declared = $this->option('init') ?: config('beam.dev.init');
        $defaulted = $declared === null;

        // The default file is `CREATE EXTENSION`, which is Postgres and nothing else. Defaulting it
        // onto a SQLite or MySQL scratch database would turn a working invocation into a hard error
        // about a file the caller never asked for — the opposite of what this default is for.
        if ($defaulted && $driver !== 'pgsql') {
            return [[], false];
        }

        $files = $defaulted ? [$this->packagedInitFile()] : (array) $declared;

        $files = array_values(array_map(strval(...), $files));

        $resolved = array_values(array_map(
            static fn ($path) => $harness->resolveProjectPath($path, base_path()),
            $files,
        ));

        foreach ($files as $index => $file) {
            if (! is_file($resolved[$index])) {
                throw new RuntimeException(
                    'Init SQL file ['.$file.'] was not found. Looked under: '
                    .implode(', ', $harness->roots()).'. Pass an absolute path if it lives elsewhere. '
                    .'(Under a package testbench the application base path is the vendored skeleton, '
                    .'not the repo you are standing in.)'
                );
            }
        }

        return [$resolved, $defaulted];
    }

    /**
     * The canonical provisioning SQL this package ships.
     *
     * Absolute, and resolved off `__DIR__` rather than named in `config/beam/dev.php`, because that
     * config file gets PUBLISHED into a host: a path literal that means "next to this package" stops
     * meaning that the moment the file is copied into `~/Herd/<host>/config/`. So the config carries
     * `null` — a value that survives publishing — and the path is computed here.
     */
    private function packagedInitFile(): string
    {
        return dirname(__DIR__, 2).'/database/init/extensions.sql';
    }

    /**
     * Say which statement could not be provisioned, and what to install — not that "provisioning failed".
     *
     * This only runs on the defaulted path, where a failure is not fatal: the caller declared nothing,
     * so an unavailable extension may well be one this project never uses. What it must not do is
     * stay quiet, because the next thing that happens is a suite failing in bulk with an error that
     * names a migration.
     *
     * @param  list<array{statement: string, error: string}>  $failures
     */
    private function reportProvisioningFailures(array $failures): void
    {
        if ($failures === []) {
            return;
        }

        $this->newLine();
        $this->components->warn(count($failures).' provisioning statement(s) could not run on this server. '
            .'The database was still created, and a suite needing any of these will fail in bulk on a '
            .'migration rather than here:');

        foreach ($failures as $failure) {
            $extension = ProvisioningSql::extensionIn($failure['statement']);

            $this->line($extension === null
                ? '  <comment>'.$failure['statement'].'</comment> — '.$failure['error']
                : '  <comment>'.$extension.'</comment> — '.ProvisioningSql::hintFor($extension));
        }

        $this->line('  Once installed, re-run with <info>--drop-existing</info>. To accept a database '
            .'without them, pass <info>--no-init</info> and this warning goes away.');
    }

    /**
     * Emit the selected connection and every env var that must point at the scratch database.
     *
     * This is the step that is easy to get half-right by hand and is the reason isolation "doesn't
     * work" when someone tries it. A project often reads its test database from one variable while
     * other connections on the same server read another, so overriding only the first still leaves
     * part of the app talking to the shared database.
     *
     * There are now two sources for the list and they are UNIONED, never chosen between:
     * `config('beam.dev.env')` is what the project declared, and {@see SuiteHarness} is what its test
     * files are observed to read. Tower declared nothing and read `TEST_DB_DATABASE`; the old
     * config-only list emitted `DB_DATABASE` and the suite ignored it completely. Setting a variable
     * the suite happens to ignore costs nothing; failing to set one it reads is the entire defect.
     *
     * $connection selects the Laravel connection, while $value is what each database-name variable
     * must be SET to and $name is what the database is CALLED — the same string on a server engine,
     * a path and a name on SQLite. Emitting the name where the value belongs is how an isolated run
     * silently lands back on a database that does not exist.
     */
    private function emitEnv(
        SuiteHarness $harness,
        array $vars,
        string $value,
        string $name,
        string $connection,
        ?string $replacing,
    ): void {
        $assignments = implode(' ', array_merge(
            ["DB_CONNECTION={$connection}"],
            array_map(static fn ($var) => "{$var}={$value}", $vars),
        ));

        $this->newLine();
        $this->reportEnvProvenance($harness);

        $this->line('Run your suite against it:');
        $this->line("  <info>{$assignments}</info> php artisan test");

        if ($replacing !== null) {
            $this->newLine();
            $this->line("  (those override <comment>{$replacing}</comment> for this run only — nothing on disk changes)");
        }

        // A SEED rehearsed against this database still writes the checkout's storage/ (beam-ux's body mirror and
        // compiled artifacts follow the disk, not the connection). Name a scratch path, but do not print a bare env
        // assignment beside the suite recipe: callers carried it into suites and hid their authored nav source.
        $this->newLine();
        $this->line('Rehearsing a seed or import against it? Keep beam-ux\'s files (body mirrors, compiled artifacts) out of storage/ too;');
        $this->line('  other disks a seed writes (local/public, media, tenancy, logs) still target this checkout:');
        $this->line('  beam-ux scratch path: <info>'.rtrim(sys_get_temp_dir(), '/').'/'.$name.'-storage</info> (delete it when you reap the database)');
        $this->line('  <error>Do not export BEAM_SCRATCH_STORAGE_ROOT into the suite environment.</error> Scope it to the separate seed/import process only.');

        $this->reportOverriddenPins($harness, [...$vars, 'DB_CONNECTION']);
        $this->explainParallelDerivation($name);
        $this->warnAboutMemoryLimit();

        $this->newLine();
        $this->line('Keep it: the next run with the same slug reuses it (one long-lived scratch database per seat).');
        $this->line('Drop scratch databases in a batch at the end of the working session, not after each run:');
        $this->line('  <info>php artisan splicewire:beam:dev:drop-db '.$name
            .($connection === (string) config('database.default') ? '' : " --connection={$connection}").'</info>');

        if (app(DropGuard::class)->refuseOwnScratch($name, $connection, (string) config('beam.dev.prefix', 'test_'), named: true) === null) {
            $this->newLine();
            $this->line("Only if connection [{$connection}] is configured to use this owned scratch database [{$name}]:");
            $this->line("  <info>php artisan splicewire:beam:dev:drop-db {$name} --connection={$connection} --own-scratch={$name}</info>");
            $this->line('  Production and active-session safeguards still apply.');
        }
    }

    /**
     * Say where the emitted variable list came from, every time.
     *
     * A tool that silently guesses right is indistinguishable from one that silently guesses wrong,
     * and this one guessed wrong for months. Naming the files the extra variables were read out of
     * makes the claim checkable in one `cat`; saying "no evidence found" when the scan came back
     * empty makes the fallback visible rather than confident.
     */
    private function reportEnvProvenance(SuiteHarness $harness): void
    {
        $discovered = $harness->undeclaredEnvVars();

        if ($discovered === []) {
            $sources = $harness->sources();

            $this->line($sources === []
                ? '<comment>No test-harness files were found to read env var names from</comment> — emitting the configured list only.'
                : '<comment>No database env var beyond the configured list was found in</comment> '.implode(', ', $sources).'.');

            $this->newLine();

            return;
        }

        $this->line('Read from this project\'s test harness: <info>'.implode(', ', $discovered).'</info> '
            .'(in '.implode(', ', $harness->sources()).').');
        $this->line('Add to <comment>config(\'beam.dev.env\')</comment> to declare rather than rediscover.');
        $this->newLine();
    }

    /**
     * Name the phpunit pins that were looked at and do NOT stand in the way.
     *
     * A caller who opens phpunit.xml, finds their variable hardcoded, and concludes the override
     * cannot work is reasoning correctly from incomplete information — and that is exactly the
     * inference that turned a healthy isolated run at `~/Herd/audiostud` into a reported defect.
     * PHPUnit only overwrites a shell value when the pin carries `force="true"`.
     */
    private function reportOverriddenPins(SuiteHarness $harness, array $vars): void
    {
        $pins = $harness->overriddenPins($vars);

        if ($pins === []) {
            return;
        }

        $this->newLine();
        $this->line('  (your phpunit config pins '.implode(', ', $pins).' — without <comment>force="true"</comment> '
            .'PHPUnit keeps the shell value, so the override above still wins)');
    }

    /**
     * Say where a parallel run's data will actually be, because it is not in the database just named.
     *
     * `--parallel` derives one database per worker from the base name and migrates into those; the
     * base is left EMPTY. That empty base is the signature of a parallel run that worked, and it has
     * already been read once as proof that isolation failed — the databases were there the whole
     * time, one name over. An instrument that looks in the wrong place reports failure just as
     * confidently as one that reports success.
     *
     * Worth knowing too: the derivation is `<base>_test_<token>`, so the per-worker names are only as
     * unique as the base. Two concurrent runs sharing a base name share every worker database with
     * each other — which is the argument for a session-scoped base, i.e. for this command.
     */
    private function explainParallelDerivation(string $name): void
    {
        $this->newLine();
        $this->line("  (running <comment>--parallel</comment>? the workers use <info>{$name}_test_1</info>, "
            ."<info>{$name}_test_2</info>, … and <info>{$name}</info> itself stays EMPTY. An empty base "
            .'database is what a working parallel run looks like, not a failed override.)');
    }

    /**
     * PHP's default `memory_limit` is 128M, and a large suite that hits it dies MID-RUN: it prints
     * the failures it had so far, emits no summary line, and exits 0. That reads as a pass to
     * anything automated and as an ordinary partial failure list to a human — so the run this command
     * just isolated can still be measured wrong for a reason that has nothing to do with the database.
     *
     * Warn from the actual value rather than unconditionally, so the note carries information.
     */
    private function warnAboutMemoryLimit(): void
    {
        $limit = $this->memoryLimitBytes();

        if ($limit === null || $limit >= 512 * 1024 * 1024) {
            return;
        }

        $this->newLine();
        $this->line('  <comment>⚠ PHP memory_limit is '.ini_get('memory_limit').'.</comment> A large suite can die on '
            .'memory mid-run, print its failures, emit NO summary line, and still exit 0. Run with '
            .'<info>php -d memory_limit=2G</info>, and check for the run summary (pest/phpunit print a '
            .'`Tests:` line; a JSON reporter prints a final object) before believing any result.');
    }

    private function memoryLimitBytes(): ?int
    {
        $raw = trim((string) ini_get('memory_limit'));

        if ($raw === '' || $raw === '-1') {
            return null;
        }

        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
