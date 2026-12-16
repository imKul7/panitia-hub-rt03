<?php

namespace App\Console\Commands;

use App\Support\BackupRestoreService;
use Illuminate\Console\Command;

final class BackupData extends Command
{
    protected $signature = 'panitia:backup {--path= : Direktori tujuan backup (default storage/app/backups/rt03-timestamp)}';

    protected $description = 'Buat snapshot terverifikasi SHA-256 untuk seluruh tabel database dan berkas privat RT 03';

    public function handle(BackupRestoreService $service): int
    {
        $path = $this->option('path') ?: storage_path('app/backups/rt03-'.now()->format('Ymd-His'));
        $result = $service->backup($path);

        $this->info('Backup berhasil disimpan dan diverifikasi:');
        $this->line('  Lokasi : '.$result['path']);
        $this->line('  Tabel  : '.$result['tables'].' ('.$result['rows'].' baris)');
        $this->line('  Berkas : '.$result['files'].' file privat');
        $this->line('  SHA256 : '.$result['database_sha256']);

        return self::SUCCESS;
    }
}
