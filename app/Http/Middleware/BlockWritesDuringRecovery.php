<?php

namespace App\Http\Middleware;

use App\Support\BackupRestoreService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks application write requests if an active restore is running or if a
 * previous restore was interrupted after DB commit and still requires recovery.
 * Survives container restarts because journals live on persistent private storage.
 */
final class BlockWritesDuringRecovery
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        if (Cache::get('rt03:restore_in_progress') === true
            || BackupRestoreService::hasUnresolvedRecovery()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Sistem sedang dalam mode pemulihan data. Perubahan sementara diblokir.',
                ], 503);
            }

            return response('Sistem sedang dalam mode pemulihan data. Perubahan sementara diblokir.', 503, [
                'Retry-After' => '60',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return $next($request);
    }
}
