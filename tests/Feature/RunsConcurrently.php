<?php

namespace Tests\Feature;

use App\Domain\Identity\Models\User;
use Error;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;
use Symfony\Component\Process\Process;

/** Second sessions and separate PHP processes, for tests of truly simultaneous work. */
trait RunsConcurrently
{
    private function startProcess(string $operation, string $first, string $second): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Fixtures/concurrent-operation.php'), $operation, $this->tenantA->id, $this->admin->id, $first, $second],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => DB::getDatabaseName(), 'DB_URL' => ''],
            timeout: 20,
        );
        $process->start();

        return $process;
    }

    /** @var list<Connection> */
    private array $connections = [];

    private function outcome(Process $process): string
    {
        $process->wait();

        return $process->getOutput().$process->getErrorOutput();
    }

    /** A separate session of the runtime role, inside a tenant transaction. */
    private function connect(): Connection
    {
        $config = DB::getConfig();
        $connection = pg_connect(sprintf(
            "host='%s' port='%s' dbname='%s' user='%s' password='%s'",
            ...array_map(fn (string $key) => addcslashes((string) $config[$key], "\\'"), ['host', 'port', 'database', 'username', 'password']),
        ), PGSQL_CONNECT_FORCE_NEW);
        $this->connections[] = $connection;
        pg_query($connection, 'begin');
        pg_query_params($connection, "select set_config('app.current_tenant_id', $1, true)", [$this->tenantA->id]);

        return $connection;
    }

    /** The same, or the one given, signed in as this person. */
    private function connectAs(User $user, ?Connection $connection = null): Connection
    {
        $connection ??= $this->connect();
        pg_query_params($connection, "select set_config('app.sign_in', $1, true)", [$this->openSignIn($user)]);

        return $connection;
    }

    /** Laravel calls this after each test. After a failure, an open transaction would block the clean-up, and with it every later test. */
    protected function tearDownRunsConcurrently(): void
    {
        foreach ($this->connections as $connection) {
            try {
                pg_close($connection);
            } catch (Error) {
                // Closed by the test.
            }
        }

        $this->connections = [];
    }

    /** A role sees only its own sessions wait, so name the connection of the role that does. */
    private function waitUntilBlocked(int $sessions, ?string $connection = null): void
    {
        for ($i = 0; $i < 150; $i++) {
            if (DB::connection($connection)->scalar("select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'") >= $sessions) {
                $this->addToAssertionCount(1);

                return;
            }

            usleep(100_000);
        }

        $this->fail('The sessions never waited for each other.');
    }
}
