<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * Bounded database readiness helper designed for Railway Free cold-start / sleeping MySQL.
 *
 * - Zero overhead when DB is already connected (succeeds on first check without sleeping).
 * - Retries ONLY transient connection-refused / sleeping-server errors within a strict time budget.
 * - Never hides permanent configuration errors (Access denied, Unknown database, syntax errors).
 * - Never retries mutating HTTP requests (enforced by EnsureDatabaseReady middleware).
 */
final class DatabaseReadiness
{
    /**
     * Determine whether an exception represents a transient database unavailability
     * (e.g. MySQL waking up from Railway Free sleep: SQLSTATE[HY000] [2002] Connection refused).
     */
    public static function isTransientConnectionError(Throwable $e): bool
    {
        $chain = $e;
        while ($chain !== null) {
            if ($chain instanceof PDOException || $chain instanceof QueryException) {
                $msg = strtolower($chain->getMessage());

                // Never treat permanent auth / schema / syntax errors as transient.
                foreach ([
                    'access denied',
                    'unknown database',
                    'syntax error',
                    'base table or view not found',
                    'column not found',
                    'integrity constraint violation',
                ] as $permanent) {
                    if (str_contains($msg, $permanent)) {
                        return false;
                    }
                }

                foreach ([
                    '[2002]',
                    '[2006]',
                    '[2013]',
                    '[1040]',
                    'connection refused',
                    'server has gone away',
                    "can't connect to mysql",
                    'lost connection to mysql',
                    'connection timed out',
                    'no such file or directory',
                    'too many connections',
                    'network is unreachable',
                    'temporary failure in name resolution',
                ] as $transient) {
                    if (str_contains($msg, $transient)) {
                        return true;
                    }
                }
            }
            $chain = $chain->getPrevious();
        }

        return false;
    }

    /**
     * Wait for the default database connection to become ready using bounded exponential backoff.
     *
     * @param  int            $maxWaitMs  Total wait budget in milliseconds (0 = single probe, no retry).
     * @param  callable|null  $probe      Optional custom probe for deterministic testing.
     * @param  callable|null  $sleeper    Optional custom sleeper(int $ms) for deterministic testing.
     * @return array{ready: bool, attempts: int, elapsed_ms: int, last_error: ?Throwable}
     */
    public static function waitUntilReady(
        int $maxWaitMs = 9000,
        ?callable $probe = null,
        ?callable $sleeper = null
    ): array {
        $probe ??= static function (): void {
            DB::purge();
            DB::connection()->getPdo();
        };
        $sleeper ??= static function (int $ms): void {
            if ($ms > 0) {
                usleep($ms * 1000);
            }
        };

        // Fast path: if already connected and no custom probe is injected, verify once without purging.
        if (func_num_args() < 2) {
            try {
                DB::connection()->getPdo();
                return ['ready' => true, 'attempts' => 1, 'elapsed_ms' => 0, 'last_error' => null];
            } catch (Throwable $firstError) {
                if (! self::isTransientConnectionError($firstError)) {
                    throw $firstError;
                }
                if ($maxWaitMs <= 0) {
                    return ['ready' => false, 'attempts' => 1, 'elapsed_ms' => 0, 'last_error' => $firstError];
                }
            }
        }

        $budgetMs = max(0, $maxWaitMs);
        $backoffStepsMs = [300, 600, 1000, 1500, 2000, 2000, 2000];
        $elapsedMs = 0;
        $attempts = 0;
        $lastError = null;

        while (true) {
            $attempts++;
            try {
                $probe();
                return [
                    'ready' => true,
                    'attempts' => $attempts,
                    'elapsed_ms' => $elapsedMs,
                    'last_error' => null,
                ];
            } catch (Throwable $e) {
                if (! self::isTransientConnectionError($e)) {
                    throw $e;
                }
                $lastError = $e;
            }

            if ($elapsedMs >= $budgetMs) {
                return [
                    'ready' => false,
                    'attempts' => $attempts,
                    'elapsed_ms' => $elapsedMs,
                    'last_error' => $lastError,
                ];
            }

            $stepIndex = min($attempts - 1, count($backoffStepsMs) - 1);
            $sleepMs = min($backoffStepsMs[$stepIndex], $budgetMs - $elapsedMs);
            $sleeper($sleepMs);
            $elapsedMs += $sleepMs;
        }
    }
}
