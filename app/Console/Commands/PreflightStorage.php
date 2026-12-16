<?php

namespace App\Console\Commands;

use App\Support\PrivateStorage;
use Illuminate\Console\Command;

final class PreflightStorage extends Command
{
    protected $signature = 'panitia:preflight-storage {--require-mount : Wajibkan verifikasi mountpoint volume Linux (/proc/mounts)}';

    protected $description = 'Verifikasi fail-closed kesiapan penyimpanan berkas privat persisten sebelum production berjalan';

    public function handle(): int
    {
        try {
            $result = PrivateStorage::assertProductionReady((bool) $this->option('require-mount'));
        } catch (\Throwable $e) {
            $this->error('Preflight private storage GAGAL: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->info('Preflight private storage LULUS:');
        $this->line('  Disk          : '.$result['disk']);
        if ($result['root']) {
            $this->line('  Root          : '.$result['root']);
        }
        $this->line('  Write/Read/Del: OK');
        $this->line('  Volume Mount  : '.($result['mount_verified'] ? 'TERVERIFIKASI' : 'tidak diwajibkan pada mode ini'));

        return self::SUCCESS;
    }
}
