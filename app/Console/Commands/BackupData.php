<?php

namespace App\Console\Commands;

use App\Support\BackupRestoreService;
use Illuminate\Console\Command;

final class BackupData extends Command
{
    protected $signature = 'panitia:backup
        {--path= : Direktori lokal backup (default storage/app/backups/rt03-timestamp)}
        {--disk= : Disk eksternal tujuan upload backup terenkripsi (default RT03_BACKUP_DISK)}
        {--keep=14 : Jumlah snapshot lokal terbaru yang dipertahankan oleh kebijakan retensi}';

    protected $description = 'Buat snapshot terenkripsi AES-256-GCM & terautentikasi HMAC untuk database dan berkas privat RT 03';

    public function handle(BackupRestoreService $service): int
    {
        $externalDisk = $this->option('disk') ?: (string) config('filesystems.backup_disk', '');

        if (app()->environment('production') && $externalDisk === '') {
            $this->error('Pada production, backup wajib dikirim ke disk eksternal terpisah (set RT03_BACKUP_DISK atau --disk=...).');
            return self::FAILURE;
        }

        $baseDir = storage_path('app/backups');
        $path = $this->option('path') ?: $baseDir.DIRECTORY_SEPARATOR.'rt03-'.now()->format('Ymd-His');

        try {
            $result = $service->backup($path, null, $externalDisk !== '' ? $externalDisk : null);
            $pruned = $service->pruneRetention(dirname($path), max(1, (int) $this->option('keep')));
        } catch (\Throwable $e) {
            $this->error('Backup GAGAL: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->info('Backup terenkripsi berhasil dibuat dan diverifikasi:');
        $this->line('  Lokasi     : '.$result['path']);
        $this->line('  Tabel      : '.$result['tables'].' ('.$result['rows'].' baris)');
        $this->line('  Berkas     : '.$result['files'].' file privat terenkripsi');
        $this->line('  Cipher SHA : '.$result['database_ciphertext_sha256']);
        if ($result['external_disk']) {
            $this->line('  Eksternal  : '.$result['external_disk'].' (terunggah)');
        }
        if ($pruned > 0) {
            $this->line('  Retensi    : '.$pruned.' snapshot lama dibersihkan');
        }

        return self::SUCCESS;
    }
}
