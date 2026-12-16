<?php

namespace App\Http\Middleware;

use App\Support\DatabaseReadiness;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures database readiness before session/controller execution on Railway Free cold starts.
 *
 * - Safe read methods (GET, HEAD): bounded exponential backoff (default up to 9s) so users
 *   get HTTP 200 seamlessly when MySQL wakes from sleep (~5-7s) without manual refresh.
 * - Write methods (POST, PUT, PATCH, DELETE): ZERO retry (0ms budget) to strictly prevent
 *   duplicate transactions, approvals, or partial writes.
 * - If DB remains unavailable: returns lightweight branded HTTP 503 with Retry-After header.
 */
class EnsureDatabaseReady
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up')) {
            return $next($request);
        }

        $isSafeRead = in_array($request->method(), ['GET', 'HEAD'], true);
        $maxWaitMs = $isSafeRead
            ? (int) config('database.cold_start_wait_ms', 9000)
            : 0;

        $result = DatabaseReadiness::waitUntilReady($maxWaitMs);

        if (! $result['ready']) {
            $retryAfter = max(2, (int) config('database.retry_after_seconds', 5));

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Layanan sedang menyiapkan koneksi database. Silakan coba lagi sebentar lagi.',
                ], 503, [
                    'Retry-After' => (string) $retryAfter,
                    'Cache-Control' => 'no-store, private',
                ]);
            }

            $isWrite = ! $isSafeRead;
            $safeTarget = $isWrite ? DatabaseReadiness::safeReturnTarget($request, 'before_submit') : null;

            return response()->view('errors.service-warming', [
                'retryAfter' => $retryAfter,
                'isWriteAttempt' => $isWrite,
                'writePhase' => $isWrite ? 'before_submit' : null,
                'safeReturn' => $safeTarget,
            ], 503, [
                'Retry-After' => (string) $retryAfter,
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $next($request);
    }
}
