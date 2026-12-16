<?php

namespace App\Console\Commands;

use App\Support\BackupRestoreService;
use App\Support\RestoreException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

final class RestoreData extends Command
{
    protected $signature = 'panitia:restore
        {path : Direktori backup lokal ATAU prefix snapshot saat menggunakan --from-disk}
        {--from-disk= : Unduh snapshot terenkripsi dari disk eksternal sebelum verifikasi/restore}
        {--verify-only : Hanya verifikasi autentikasi HMAC, dekripsi GCM, checksum, dan skema}
        {--confirm= : Wajib isi RESTORE-RT03-VERIFIED untuk eksekusi restore}';

    protected $description = 'Verifikasi atau pulihkan database & berkas privat RT 03 dengan maintenance mode, pre-snapshot, dan compensating recovery';

    public function handle(BackupRestoreService $service): int
    {
        $path = (string) $this->argument('path');
        $fromDisk = (string) ($this->option('from-disk') ?: '');
        $tempDownloadDir = null;
        $enteredMaintenance = false;
        $keepMaintenanceOn = false;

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

            if (!app()->isDownForMaintenance()) {
                Artisan::call('down', ['--retry' => 60]);
                $enteredMaintenance = true;
            }
            // Signal any active queue workers to exit cleanly before mutating DB/files.
            Artisan::call('queue:restart');

            $result = $service->restore($path);
            $this->info('Restore selesai: '.$result['tables'].' tabel ('.$result['rows'].' baris) dan '.$result['files'].' berkas privat dipulihkan.');
            $this->line('  Jurnal audit       : '.$result['journal_path']);
            $this->line('  Snapshot pra-restore: '.$result['pre_restore_snapshot']);

            return self::SUCCESS;
        } catch (RestoreException $e) {
            $statusLabel = match ($e->recoveryState) {
                RestoreException::STATE_UNTOUCHED => 'Database & file belum disentuh',
                RestoreException::STATE_DB_ROLLED_BACK => 'Transaksi DB di-rollback, file belum disentuh',
                RestoreException::STATE_COMPENSATED_ROLLED_BACK => 'Gagal saat promosi file pasca-DB commit; compensating rollback DB & file BERHASIL',
                RestoreException::STATE_INCONSISTENT_REQUIRES_RECOVERY => 'KRITIS — DB sudah commit, promosi file & rollback gagal; MAINTENANCE MODE TETAP AKTIF',
                default => $e->recoveryState,
            };

            if ($e->recoveryState === RestoreException::STATE_INCONSISTENT_REQUIRES_RECOVERY) {
                $keepMaintenanceOn = true;
            }

            $this->error('Restore GAGAL ['.$statusLabel.']: '.$e->getMessage());
            if ($e->journalPath) {
                $this->line('  Jurnal audit       : '.$e->journalPath);
            }
            if ($e->preRestoreSnapshotPath) {
                $this->line('  Snapshot pra-restore: '.$e->preRestoreSnapshotPath);
            }
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('Restore GAGAL sebelum proses pemulihan dijalankan: '.$e->getMessage());
            return self::FAILURE;
        } finally {
            if ($enteredMaintenance && !$keepMaintenanceOn) {
                Artisan::call('up');
            }
            if ($tempDownloadDir !== null && File::isDirectory($tempDownloadDir)) {
                File::deleteDirectory($tempDownloadDir);
            }
        }
    }
}
