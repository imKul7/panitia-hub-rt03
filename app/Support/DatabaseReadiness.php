<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * Bounded database readiness helper designed for Railway Free cold-start / sleeping MySQL.
 *
 * - Minimal overhead when DB is already connected (succeeds on first check without purging or sleeping).
 * - Measures actual monotonic wall-clock time (probe execution + sleep) so slow connection timeouts
 *   cannot overrun the configured wait budget.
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
     * @param  int            $maxWaitMs  Total monotonic wait budget in milliseconds (0 = single probe, no retry).
     * @param  callable|null  $probe      Optional custom probe(int $attempt) for deterministic testing.
     * @param  callable|null  $sleeper    Optional custom sleeper(int $ms) for deterministic testing.
     * @param  callable|null  $clock      Optional monotonic clock returning milliseconds (int).
     * @return array{ready: bool, attempts: int, elapsed_ms: int, last_error: ?Throwable}
     */
    public static function waitUntilReady(
        int $maxWaitMs = 9000,
        ?callable $probe = null,
        ?callable $sleeper = null,
        ?callable $clock = null
    ): array {
        $probe ??= static function (int $attempt): void {
            if ($attempt > 1) {
                DB::purge();
            }
            DB::connection()->getPdo();
        };
        $sleeper ??= static function (int $ms): void {
            if ($ms > 0) {
                usleep($ms * 1000);
            }
        };
        $clock ??= static fn (): int => (int) floor(hrtime(true) / 1_000_000);

        $budgetMs = max(0, $maxWaitMs);
        $backoffStepsMs = [300, 600, 1000, 1500, 2000, 2000, 2000];
        $startedAtMs = $clock();
        $attempts = 0;
        $lastError = null;

        while (true) {
            $attempts++;
            try {
                $probe($attempts);
                return [
                    'ready' => true,
                    'attempts' => $attempts,
                    'elapsed_ms' => max(0, $clock() - $startedAtMs),
                    'last_error' => null,
                ];
            } catch (Throwable $e) {
                if (! self::isTransientConnectionError($e)) {
                    throw $e;
                }
                $lastError = $e;
            }

            $elapsedMs = max(0, $clock() - $startedAtMs);
            $remainingMs = $budgetMs - $elapsedMs;
            if ($remainingMs <= 0) {
                return [
                    'ready' => false,
                    'attempts' => $attempts,
                    'elapsed_ms' => $elapsedMs,
                    'last_error' => $lastError,
                ];
            }

            $stepIndex = min($attempts - 1, count($backoffStepsMs) - 1);
            $sleepMs = min($backoffStepsMs[$stepIndex], $remainingMs);
            $sleeper($sleepMs);
        }
    }

    /**
     * Resolve a safe same-origin GET URL for a failed mutating request (POST/PUT/PATCH/DELETE)
     * so users never trigger HTTP 405 or duplicate form submissions from the 503 fallback page.
     *
     * @return array{url: string, label: string, secondary_url: string, secondary_label: string}
     */
    public static function safeReturnTarget(Request $request, string $writePhase = 'before_submit'): array
    {
        $isWorkspace = $request->is('app') || $request->is('app/*');
        $fallbackUrl = $isWorkspace ? '/app' : '/';
        $secondaryUrl = $isWorkspace ? '/app' : '/';
        $secondaryLabel = $isWorkspace ? 'Ke Dashboard' : 'Ke Beranda';

        // 1. Prefer a validated same-origin GET referer path when available.
        $referer = $request->header('referer');
        if (is_string($referer) && $referer !== '') {
            $from = parse_url($referer);
            $target = parse_url($request->fullUrl());
            $sameOrigin = is_array($from)
                && is_array($target)
                && ($from['scheme'] ?? '') === ($target['scheme'] ?? '')
                && ($from['host'] ?? '') === ($target['host'] ?? '')
                && ($from['port'] ?? null) === ($target['port'] ?? null);

            $path = $sameOrigin ? ($from['path'] ?? '/') : '';
            if ($sameOrigin && str_starts_with($path, '/') && ! self::isWriteOnlyPath($path)) {
                $safeUrl = $path . (isset($from['query']) && $from['query'] !== '' ? '?' . $from['query'] : '');
                return [
                    'url' => $safeUrl,
                    'label' => $writePhase === 'in_progress' ? 'Periksa Riwayat Data' : 'Kembali ke Halaman Sebelumnya',
                    'secondary_url' => $secondaryUrl,
                    'secondary_label' => $secondaryLabel,
                ];
            }
        }

        // 2. Map known workspace write prefixes to their safe GET listing/history page.
        $path = '/' . ltrim($request->path(), '/');
        $moduleMap = [
            '/app/keuangan' => ['/app/keuangan', 'Periksa Riwayat Keuangan'],
            '/app/pengajuan' => ['/app/pengajuan', 'Periksa Daftar Pengajuan'],
            '/app/tugas' => ['/app/tugas', 'Periksa Daftar Tugas'],
            '/app/catatan' => ['/app/catatan', 'Periksa Catatan Divisi'],
            '/app/lomba' => ['/app/lomba', 'Periksa Daftar Lomba'],
            '/app/peserta' => ['/app/peserta', 'Periksa Daftar Peserta'],
            '/app/hasil' => ['/app/hasil', 'Periksa Hasil Lomba'],
            '/app/hadiah' => ['/app/hadiah', 'Periksa Daftar Hadiah'],
            '/app/inventaris' => ['/app/inventaris', 'Periksa Daftar Inventaris'],
            '/app/jadwal' => ['/app/jadwal', 'Periksa Jadwal & Acara'],
            '/app/pengumuman' => ['/app/pengumuman', 'Periksa Pengumuman'],
            '/app/galeri' => ['/app/galeri', 'Periksa Galeri Foto'],
            '/app/dokumen' => ['/app/dokumen', 'Periksa Dokumen Sekretariat'],
            '/app/panduan' => ['/app/panduan', 'Periksa Panduan & SOP'],
            '/app/ruang-mentor' => ['/app/ruang-mentor', 'Periksa Ruang Mentor'],
            '/app/struktur' => ['/app/struktur', 'Periksa Struktur Panitia'],
            '/app/periode' => ['/app/periode', 'Periksa Kelola Periode'],
            '/app/profil' => ['/app/profil', 'Kembali ke Profil'],
            '/login' => ['/login', 'Kembali ke Halaman Login'],
        ];

        foreach ($moduleMap as $prefix => [$safeUrl, $label]) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return [
                    'url' => $safeUrl,
                    'label' => $writePhase === 'in_progress' ? $label : 'Kembali ke Halaman Sebelumnya',
                    'secondary_url' => $secondaryUrl,
                    'secondary_label' => $secondaryLabel,
                ];
            }
        }

        return [
            'url' => $fallbackUrl,
            'label' => $isWorkspace ? 'Ke Dashboard Panitia' : 'Ke Beranda',
            'secondary_url' => '/',
            'secondary_label' => 'Ke Beranda',
        ];
    }

    private static function isWriteOnlyPath(string $path): bool
    {
        foreach ([
            '/review',
            '/serahkan',
            '/pergerakan',
            '/reset-password',
            '/logout',
            '/status',
        ] as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
