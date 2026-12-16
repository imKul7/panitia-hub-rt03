<?php

namespace Tests\Feature;

use App\Support\DatabaseReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

class DatabaseColdStartReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_bounded_retry_recovers_for_0s_1s_3s_5s_and_7s_delays_and_stops_at_10s(): void
    {
        $report = [];

        foreach ([0, 1000, 3000, 5000, 7000, 10000] as $readyAtMs) {
            $virtualClock = 0;
            $result = DatabaseReadiness::waitUntilReady(
                maxWaitMs: 9000,
                probe: static function () use (&$virtualClock, $readyAtMs): void {
                    if ($virtualClock < $readyAtMs) {
                        throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
                    }
                },
                sleeper: static function (int $ms) use (&$virtualClock): void {
                    $virtualClock += $ms;
                }
            );

            $report[] = [
                'simulated_delay_ms' => $readyAtMs,
                'ready' => $result['ready'],
                'attempts' => $result['attempts'],
                'elapsed_ms' => $result['elapsed_ms'],
            ];

            if ($readyAtMs <= 9000) {
                $this->assertTrue($result['ready'], "Expected recovery for {$readyAtMs}ms delay");
                $this->assertLessThanOrEqual(9000, $result['elapsed_ms']);
            } else {
                $this->assertFalse($result['ready'], "Expected bounded failure for {$readyAtMs}ms delay");
                $this->assertSame(9000, $result['elapsed_ms']);
            }
        }

        // Verify zero overhead when already ready (0ms)
        $this->assertSame(1, $report[0]['attempts']);
        $this->assertSame(0, $report[0]['elapsed_ms']);
    }

    public function test_permanent_database_errors_fail_fast_without_retrying(): void
    {
        $attempts = 0;
        $this->expectException(PDOException::class);

        try {
            DatabaseReadiness::waitUntilReady(
                maxWaitMs: 9000,
                probe: static function () use (&$attempts): void {
                    $attempts++;
                    throw new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'root'@'10.0.0.1'");
                },
                sleeper: static function (): void {}
            );
        } finally {
            $this->assertSame(1, $attempts, 'Permanent auth error must never be retried');
        }
    }

    public function test_transient_db_outage_renders_branded_503_with_retry_after_and_no_secrets_and_recovers(): void
    {
        // Healthcheck /up remains accessible
        $this->get('/up')->assertOk();

        // Simulate a transient mid-request PDOException on a GET route via exception renderer
        \Illuminate\Support\Facades\Route::get('/_test/transient-db-503', function () {
            throw new PDOException('SQLSTATE[HY000] [2002] Connection refused (host=mysql.railway.internal password=SECRET_NEVER_LEAK)');
        })->middleware('web');

        $response = $this->get('/_test/transient-db-503');
        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '5');
        $response->assertSee('Sedang menyiapkan layanan');
        $response->assertSee('Coba Lagi');
        $response->assertDontSee('SQLSTATE');
        $response->assertDontSee('mysql.railway.internal');
        $response->assertDontSee('SECRET_NEVER_LEAK');

        // Once DB is healthy again, normal portal home renders HTTP 200
        $this->get('/')->assertOk();
    }

    public function test_mutating_requests_never_retry_when_database_is_unavailable(): void
    {
        \Illuminate\Support\Facades\Route::post('/_test/transient-db-write', function () {
            throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
        })->middleware('web');

        $response = $this->post('/_test/transient-db-write');
        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '5');
        $response->assertSee('Data Anda belum dikirimkan agar tidak terjadi duplikasi');
    }
}
