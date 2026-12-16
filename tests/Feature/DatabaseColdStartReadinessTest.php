<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDatabaseReady;
use App\Support\DatabaseReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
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
                },
                clock: static function () use (&$virtualClock): int {
                    return $virtualClock;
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

    public function test_monotonic_budget_accounts_for_slow_connection_probes_and_prevents_extra_retries(): void
    {
        // Case 1: Each slow probe consumes 3000ms (e.g. TCP connect timeout).
        // With a 9000ms budget:
        //   attempt 1: 0 -> 3000ms (sleep 300 -> 3300)
        //   attempt 2: 3300 -> 6300ms (sleep 600 -> 6900)
        //   attempt 3: 6900 -> 9900ms (>= 9000ms budget exhausted -> MUST STOP immediately, no 4th attempt!)
        $virtualClock = 0;
        $sleeps = [];
        $result = DatabaseReadiness::waitUntilReady(
            maxWaitMs: 9000,
            probe: static function () use (&$virtualClock): void {
                $virtualClock += 3000;
                throw new PDOException('SQLSTATE[HY000] [2002] Connection timed out');
            },
            sleeper: static function (int $ms) use (&$virtualClock, &$sleeps): void {
                $sleeps[] = $ms;
                $virtualClock += $ms;
            },
            clock: static function () use (&$virtualClock): int {
                return $virtualClock;
            }
        );

        $this->assertFalse($result['ready']);
        $this->assertSame(3, $result['attempts']);
        $this->assertSame([300, 600], $sleeps);
        $this->assertSame(9900, $result['elapsed_ms']);

        // Case 2: First slow probe alone exceeds the entire budget -> stop immediately with 0 sleeps.
        $virtualClock2 = 0;
        $sleepCalls2 = 0;
        $result2 = DatabaseReadiness::waitUntilReady(
            maxWaitMs: 2000,
            probe: static function () use (&$virtualClock2): void {
                $virtualClock2 += 2500;
                throw new PDOException('SQLSTATE[HY000] [2002] Connection timed out');
            },
            sleeper: static function (int $ms) use (&$virtualClock2, &$sleepCalls2): void {
                $sleepCalls2++;
                $virtualClock2 += $ms;
            },
            clock: static function () use (&$virtualClock2): int {
                return $virtualClock2;
            }
        );

        $this->assertFalse($result2['ready']);
        $this->assertSame(1, $result2['attempts']);
        $this->assertSame(0, $sleepCalls2);
        $this->assertSame(2500, $result2['elapsed_ms']);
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

    public function test_transient_db_outage_on_get_renders_branded_503_with_retry_button_and_recovers(): void
    {
        // Healthcheck /up remains accessible
        $this->get('/up')->assertOk();

        // Simulate a transient mid-request PDOException on a GET route via exception renderer
        Route::get('/_test/transient-db-503', function () {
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

    public function test_mid_request_write_disconnection_shows_uncertain_status_and_safe_navigation_without_405(): void
    {
        // Condition B: DB drops DURING a mutating request (e.g. PATCH /app/pengajuan/99/review)
        Route::patch('/app/pengajuan/99/review', function () {
            throw new PDOException('SQLSTATE[HY000] [2006] MySQL server has gone away');
        })->middleware('web');

        $response = $this->patch('/app/pengajuan/99/review');
        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '5');
        $response->assertSee('Status penyimpanan belum dapat dipastikan. Periksa kembali riwayat data sebelum mengirim ulang.');
        $response->assertDontSee('Data Anda belum dikirimkan');
        $response->assertDontSee('Coba Lagi');
        // Must NEVER link GET to the write-only /review endpoint (which would cause HTTP 405)
        $response->assertDontSee('/app/pengajuan/99/review');
        $response->assertSee('href="/app/pengajuan"', false);
        $response->assertSee('href="/app"', false);

        // JSON response for mid-request write disconnection also reports uncertain status
        $jsonResponse = $this->patchJson('/app/pengajuan/99/review');
        $jsonResponse->assertStatus(503);
        $jsonResponse->assertHeader('Retry-After', '5');
        $jsonResponse->assertJsonFragment([
            'message' => 'Status penyimpanan belum dapat dipastikan. Periksa kembali riwayat data sebelum mengirim ulang.',
        ]);
    }

    public function test_safe_return_target_maps_write_endpoints_and_filters_write_only_referers(): void
    {
        // Same-origin GET referer is preserved
        $reqWithReferer = Request::create('/app/keuangan', 'POST', [], [], [], [
            'HTTP_HOST' => 'panitia.test',
            'HTTP_REFERER' => 'http://panitia.test/app/keuangan?page=2',
        ]);
        $target1 = DatabaseReadiness::safeReturnTarget($reqWithReferer, 'before_submit');
        $this->assertSame('/app/keuangan?page=2', $target1['url']);

        // Write-only referer suffix is rejected in favor of safe module list URL
        $reqWriteReferer = Request::create('/app/hadiah/3/serahkan', 'POST', [], [], [], [
            'HTTP_HOST' => 'panitia.test',
            'HTTP_REFERER' => 'http://panitia.test/app/hadiah/3/serahkan',
        ]);
        $target2 = DatabaseReadiness::safeReturnTarget($reqWriteReferer, 'in_progress');
        $this->assertSame('/app/hadiah', $target2['url']);

        // Cross-origin referer is ignored (open-redirect protection)
        $reqCrossOrigin = Request::create('/app/keuangan', 'POST', [], [], [], [
            'HTTP_HOST' => 'panitia.test',
            'HTTP_REFERER' => 'https://evil.example/phish',
        ]);
        $target3 = DatabaseReadiness::safeReturnTarget($reqCrossOrigin, 'in_progress');
        $this->assertSame('/app/keuangan', $target3['url']);
    }

    public function test_before_submit_503_view_renders_pre_submit_message_and_safe_return_link(): void
    {
        $request = Request::create('/app/keuangan', 'POST');
        $safeReturn = DatabaseReadiness::safeReturnTarget($request, 'before_submit');

        $html = view('errors.service-warming', [
            'retryAfter' => 5,
            'isWriteAttempt' => true,
            'writePhase' => 'before_submit',
            'safeReturn' => $safeReturn,
        ])->render();

        $this->assertStringContainsString('sebelum penyimpanan dijalankan', $html);
        $this->assertStringNotContainsString('Coba Lagi', $html);
        $this->assertStringContainsString('href="/app/keuangan"', $html);
        $this->assertStringContainsString('href="/app"', $html);
    }
}
