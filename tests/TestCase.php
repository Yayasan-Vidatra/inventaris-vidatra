<?php

namespace Tests;

use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /** The only database any Laravel-booting test may touch. */
    public const TEST_DATABASE = 'inventaris_vidatra_test';

    /**
     * True only after {@see self::refreshApplication()} verified BOTH the
     * configured and the live database of the default connection for the
     * current application instance. Traits that rely on the database (e.g.
     * {@see Concerns\UsesMigratedTestDatabase}) refuse to run without it.
     */
    protected bool $testDatabaseVerified = false;

    /**
     * Safety guard (Tahap 5.0, extended): refuse to boot unless the default
     * connection points at the dedicated test database — never the development
     * database `inventaris_vidatra` or the E2E database.
     *
     *  1. configured: `database.connections.<default>.database` must be exactly
     *     {@see self::TEST_DATABASE} (unchanged check);
     *  2. live: `SELECT DATABASE()` on that same default connection must return
     *     exactly {@see self::TEST_DATABASE}.
     *
     * Runs inside Laravel's `setUpTheTestEnvironment()` BEFORE `setUpTraits()`, so
     * before RefreshDatabase / DatabaseTransactions / any trait setUp, and before
     * the rest of a subclass's setUp(). Tests that do not boot Laravel (plain
     * `PHPUnit\Framework\TestCase`) never reach this and never touch the database.
     *
     * On refusal the application is torn down first ({@see self::refuseTestDatabase()}):
     * PHPUnit still calls tearDown() after a failed setUp(), and nothing in a
     * tearDown may then reach a database that was not verified.
     */
    protected function refreshApplication(): void
    {
        $this->testDatabaseVerified = false;

        parent::refreshApplication();

        $default = config('database.default');
        $database = config("database.connections.{$default}.database");

        if ($database !== self::TEST_DATABASE) {
            $this->refuseTestDatabase(
                "default DB connection [{$default}] points at [{$database}], expected ["
                .self::TEST_DATABASE.']. Check phpunit.xml / .env.testing.'
            );
        }

        try {
            $live = $this->app->make('db')->connection()->selectOne('SELECT DATABASE() AS db')?->db;
        } catch (Throwable $e) {
            $this->refuseTestDatabase(
                "could not verify the live database of DB connection [{$default}]: ".$e->getMessage(),
                $e,
            );
        }

        if ($live !== self::TEST_DATABASE) {
            $this->refuseTestDatabase(
                "live database of DB connection [{$default}] is [".var_export($live, true)
                .'], expected ['.self::TEST_DATABASE.'].'
            );
        }

        $this->testDatabaseVerified = true;
    }

    /**
     * Makes the refused application unusable, THEN throws:
     *  - every open DB connection is disconnected;
     *  - the container is flushed and `$this->app` set to null, so Laravel's own
     *    tearDownTheTestEnvironment() skips its `if ($this->app)` block
     *    (beforeApplicationDestroyed callbacks, app flush);
     *  - the facade root and resolved facade instances are cleared and the global
     *    container instance is reset, so a facade call (`DB::`, `Artisan::`, …) or
     *    `app()` in a subclass tearDown() throws before any query is sent.
     *
     * The refusal always wins: every cleanup step is attempted on its own (a
     * failing step never skips the others), the facade/container reset runs in a
     * `finally`, and the `REFUSING TO RUN TESTS` exception is thrown from that
     * `finally`, so no cleanup exception can replace it. Cleanup failures are
     * appended to its message instead of being lost; `$previous` stays the
     * original cause of the refusal.
     */
    private function refuseTestDatabase(string $reason, ?Throwable $previous = null): never
    {
        $app = $this->app;
        $this->app = null;
        $this->testDatabaseVerified = false;

        $cleanupFailures = [];

        try {
            if ($app !== null) {
                try {
                    if ($app->resolved('db')) {
                        $db = $app->make('db');
                        foreach (array_keys($db->getConnections()) as $name) {
                            $db->disconnect($name);
                        }
                    }
                } catch (Throwable $e) {
                    $cleanupFailures[] = 'disconnect: '.$e->getMessage();
                }

                try {
                    $app->flush();
                } catch (Throwable $e) {
                    $cleanupFailures[] = 'application flush: '.$e->getMessage();
                }
            }
        } finally {
            try {
                Facade::clearResolvedInstances();
            } catch (Throwable $e) {
                $cleanupFailures[] = 'facade instances: '.$e->getMessage();
            }

            try {
                Facade::setFacadeApplication(null);
            } catch (Throwable $e) {
                $cleanupFailures[] = 'facade root: '.$e->getMessage();
            }

            try {
                Container::setInstance(null);
            } catch (Throwable $e) {
                $cleanupFailures[] = 'container instance: '.$e->getMessage();
            }

            $message = 'REFUSING TO RUN TESTS: '.$reason;
            if ($cleanupFailures !== []) {
                $message .= ' [cleanup after the refusal also failed — '.implode('; ', $cleanupFailures).']';
            }

            // thrown from `finally`: replaces anything still in flight, so the refusal is never masked
            throw new RuntimeException($message, 0, $previous);
        }
    }

    /**
     * Tahap 6.6 — the test suite's `CACHE_STORE=array` (.env.testing) lives for
     * the whole PHPUnit process, NOT per test — unlike RefreshDatabase, nothing
     * resets it between test methods. The new `login` RateLimiter (H-1) counts
     * hits in that same cache, so without this, two unrelated test METHODS (in
     * the same or different files) that both call `POST /api/login` with the
     * same email+IP would silently accumulate hits across tests and could start
     * failing with a spurious 429 purely because of execution order. Flushing
     * here makes every test start from a clean rate-limiter slate, same as it
     * already effectively starts from a clean database.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }
}
