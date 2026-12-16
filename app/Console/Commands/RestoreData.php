<?php

namespace App\Console\Commands;

use App\Support\BackupRestoreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

final class RestoreData extends Command
{
    protected $signature = 'panitia:restore
        {path : Direktori backup lokal ATAU prefix snapshot saat menggunakan --from-disk}
        {--from-disk= : Unduh snapshot terenkripsi dari disk eksternal sebelum verifikasi/restore}
        {--verify-only : Hanya verifikasi autentikasi HMAC, dekripsi GCM, checksum, dan skema}
        {--confirm= : Wajib isi RESTORE-RT03-VERIFIED untuk eksekusi restore}';

    protected $description = 'Verifikasi atau pulihkan database & berkas privat RT 03 secara atomik dari backup terenkripsi';

    public function handle(BackupRestoreService $service): int
    {
        $path = (string) $this->argument('path');
        $fromDisk = (string) ($this->option('from-disk') ?: '');
        $tempDownloadDir = null;

        try {
            if ($fromDisk !== '') {
                $tempDownloadDir = storage_path('framework/testing/rt03-ext-restore-'.bin2hex(random_bytes(8)));
                $path = $service->downloadFromExternalDisk($fromDisk, $path, $tempDownloadDir);
            }

            $manifest = $service->verify($path);
            $this->info('Verifikasi backup LULUS (autentikasi HMAC + AES-256-GCM + skema valid; dibuat: '.($manifest['created_at'] ?? '-').').');

            if ($this->option('verify-only')) {
                return self::SUCCESS;
            }

            if (app()->environment('production') && env('RT03_ALLOW_PRODUCTION_RESTORE') !== true && env('RT03_ALLOW_PRODUCTION_RESTORE') !== 'true') {
                $this->error('Restore destruktif pada production diblokir. Aktifkan maintenance window dan set RT03_ALLOW_PRODUCTION_RESTORE=true secara eksplisit.');
                return self::FAILURE;
            }

            if ($this->option('confirm') !== 'RESTORE-RT03-VERIFIED') {
                $this->error('Restore dibatalkan. Tambahkan --confirm=RESTORE-RT03-VERIFIED setelah memastikan prosedur pemulihan disetujui.');
                return self::FAILURE;
            }

            $result = $service->restore($path);
            $this->info('Restore atomik selesai: '.$result['tables'].' tabel ('.$result['rows'].' baris) dan '.$result['files'].' berkas privat dipulihkan.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Restore GAGAL (database tidak diubah / di-rollback): '.$e->getMessage());
            return self::FAILURE;
        } finally {
            if ($tempDownloadDir !== null && File::isDirectory($tempDownloadDir)) {
                File::deleteDirectory($tempDownloadDir);
            }
        }
    }
}
