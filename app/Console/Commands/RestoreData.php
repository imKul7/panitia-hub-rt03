<?php

namespace App\Console\Commands;

use App\Support\BackupRestoreService;
use Illuminate\Console\Command;

final class RestoreData extends Command
{
    protected $signature = 'panitia:restore {path : Direktori backup yang berisi manifest.json} {--verify-only : Hanya verifikasi checksum tanpa menimpa data} {--confirm= : Wajib isi RESTORE-RT03-VERIFIED untuk eksekusi restore}';

    protected $description = 'Verifikasi atau pulihkan database & berkas privat RT 03 dari snapshot backup';

    public function handle(BackupRestoreService $service): int
    {
        $path = (string) $this->argument('path');

        try {
            $manifest = $service->verify($path);
        } catch (\Throwable $e) {
            $this->error('Verifikasi backup gagal: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->info('Checksum backup valid (dibuat: '.($manifest['created_at'] ?? '-').').');

        if ($this->option('verify-only')) {
            return self::SUCCESS;
        }

        if ($this->option('confirm') !== 'RESTORE-RT03-VERIFIED') {
            $this->error('Restore dibatalkan. Tambahkan --confirm=RESTORE-RT03-VERIFIED setelah memastikan backup terbaru tersedia.');
            return self::FAILURE;
        }

        $result = $service->restore($path);
        $this->info('Restore selesai: '.$result['tables'].' tabel ('.$result['rows'].' baris) dan '.$result['files'].' berkas privat dipulihkan.');

        return self::SUCCESS;
    }
}
