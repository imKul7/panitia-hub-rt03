<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class PrivateStorage
{
    public static function diskName(): string
    {
        return (string) config('filesystems.private_disk', 'local');
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * Persistent, non-public directory for restore journals and pre-restore snapshots.
     * Uses RT03_PRIVATE_STORAGE_ROOT (mounted Railway Volume) when configured so
     * recovery metadata survives container crashes or replacements.
     */
    public static function recoveryRoot(): string
    {
        $explicitRecovery = (string) config('filesystems.recovery_storage_root', '');
        if ($explicitRecovery !== '') {
            return rtrim($explicitRecovery, '/\\');
        }

        $configuredRoot = (string) config('filesystems.private_storage_root', '');
        if ($configuredRoot !== '') {
            return rtrim($configuredRoot, '/\\').DIRECTORY_SEPARATOR.'.rt03-recovery';
        }

        return storage_path('app/private/.rt03-recovery');
    }

    public static function isInternalMetadataPath(string $relativePath): bool
    {
        return str_starts_with($relativePath, '.rt03-preflight/')
            || str_starts_with($relativePath, '.rt03-recovery/');
    }

    /**
     * Fail-closed preflight verification for persistent private storage.
     *
     * @return array{disk:string,root:?string,probe_ok:bool,mount_verified:bool}
     */
    public static function assertProductionReady(bool $requireMountCheck = false): array
    {
        $diskName = self::diskName();
        if (!in_array($diskName, ['local', 's3'], true)) {
            throw new RuntimeException(
                "Private storage disk '{$diskName}' tidak didukung untuk production. Gunakan 'local' (volume persisten) atau 's3' (bucket privat)."
            );
        }

        $mountVerified = false;
        $resolvedRoot = null;

        if ($diskName === 'local') {
            $configuredRoot = (string) config('filesystems.private_storage_root', '');
            if ($configuredRoot === '') {
                throw new RuntimeException(
                    'RT03_PRIVATE_STORAGE_ROOT wajib dikonfigurasi secara eksplisit pada mode production (tidak boleh memakai default container /app/storage/app/private).'
                );
            }

            $normalized = str_replace('\\', '/', rtrim($configuredRoot, '/\\'));
            $appBase = str_replace('\\', '/', rtrim(base_path(), '/\\'));

            foreach (['/app', '/tmp', '/var/tmp', $appBase] as $forbidden) {
                if ($forbidden !== '' && ($normalized === $forbidden || str_starts_with($normalized.'/', $forbidden.'/'))) {
                    throw new RuntimeException(
                        "RT03_PRIVATE_STORAGE_ROOT ('{$configuredRoot}') berada di direktori ephemeral container. Mount volume persisten di luar /app dan /tmp (misal: /data/rt03-private)."
                    );
                }
            }

            if (!is_dir($configuredRoot) && !@mkdir($configuredRoot, 0750, true) && !is_dir($configuredRoot)) {
                throw new RuntimeException("Direktori storage persisten '{$configuredRoot}' tidak dapat dibuat.");
            }
            if (!is_writable($configuredRoot)) {
                throw new RuntimeException("Direktori storage persisten '{$configuredRoot}' tidak dapat ditulisi oleh proses PHP/www-data.");
            }

            $resolvedRoot = realpath($configuredRoot) ?: $configuredRoot;

            if ($requireMountCheck) {
                $mountVerified = self::isBackedByMountedVolume($resolvedRoot);
                if (!$mountVerified) {
                    throw new RuntimeException(
                        "Path '{$resolvedRoot}' tidak terdeteksi sebagai volume mount persisten di /proc/mounts. Pastikan Railway Volume benar-benar ter-mount."
                    );
                }
            }
        } else {
            if (!class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class)) {
                throw new RuntimeException(
                    'Adapter S3/R2 (league/flysystem-aws-s3-v3) belum terpasang. Pasang paket tersebut sebelum mengaktifkan RT03_PRIVATE_DISK=s3.'
                );
            }
            $s3Config = config('filesystems.disks.s3', []);
            foreach (['bucket', 'region', 'key', 'secret'] as $requiredKey) {
                if (blank($s3Config[$requiredKey] ?? null)) {
                    throw new RuntimeException("Konfigurasi S3/R2 tidak lengkap: '{$requiredKey}' belum diisi.");
                }
            }
            if (($s3Config['visibility'] ?? 'private') === 'public') {
                throw new RuntimeException('Bucket private storage S3/R2 tidak boleh memiliki visibility public.');
            }

            // When using S3/R2 as private disk, recovery metadata must NOT fall back silently
            // to ephemeral container storage. Require either a persistent RT03_RECOVERY_STORAGE_ROOT
            // outside /app & /tmp OR an explicit external RT03_BACKUP_DISK.
            $recoveryRoot = (string) config('filesystems.recovery_storage_root', '');
            $backupDisk = (string) config('filesystems.backup_disk', '');
            if ($recoveryRoot !== '') {
                $normRec = str_replace('\\', '/', rtrim($recoveryRoot, '/\\'));
                $appBase = str_replace('\\', '/', rtrim(base_path(), '/\\'));
                foreach (['/app', '/tmp', '/var/tmp', $appBase] as $forbidden) {
                    if ($forbidden !== '' && ($normRec === $forbidden || str_starts_with($normRec.'/', $forbidden.'/'))) {
                        throw new RuntimeException(
                            "RT03_RECOVERY_STORAGE_ROOT ('{$recoveryRoot}') berada di direktori ephemeral container. Gunakan volume persisten di luar /app dan /tmp."
                        );
                    }
                }
            } elseif ($backupDisk === '') {
                throw new RuntimeException(
                    'Saat RT03_PRIVATE_DISK=s3 pada production, wajib set RT03_RECOVERY_STORAGE_ROOT (volume persisten) atau RT03_BACKUP_DISK (disk eksternal) agar metadata recovery tidak hilang saat container diganti.'
                );
            }
        }

        // Execute a real write -> read -> delete probe on the configured disk.
        $disk = self::disk();
        $probePath = '.rt03-preflight/probe-'.bin2hex(random_bytes(8)).'.tmp';
        $payload = 'rt03-preflight-'.now()->timestamp;

        if (!$disk->put($probePath, $payload)) {
            throw new RuntimeException("Gagal menulis file uji pada private storage disk '{$diskName}'.");
        }
        try {
            $readBack = $disk->get($probePath);
            if ($readBack !== $payload) {
                throw new RuntimeException("Verifikasi baca private storage disk '{$diskName}' tidak konsisten.");
            }
        } finally {
            $disk->delete($probePath);
        }

        return [
            'disk' => $diskName,
            'root' => $resolvedRoot,
            'probe_ok' => true,
            'mount_verified' => $mountVerified,
        ];
    }

    /**
     * Check Linux /proc/mounts to confirm a path lives on a persistent (non-virtual, non-root) mounted volume.
     */
    private static function isBackedByMountedVolume(string $path): bool
    {
        if (!is_readable('/proc/mounts')) {
            return false;
        }
        $normalized = rtrim(str_replace('\\', '/', $path), '/');
        $lines = @file('/proc/mounts', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return false;
        }

        // Reject virtual/ephemeral container filesystems so /tmp (tmpfs) or overlay rootfs
        // can never produce a false positive.
        $ephemeralFsTypes = [
            'tmpfs', 'ramfs', 'overlay', 'proc', 'sysfs', 'devpts',
            'cgroup', 'cgroup2', 'devtmpfs', 'mqueue', 'securityfs', 'debugfs',
        ];

        $bestMount = '/';
        $bestFsType = '';
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', $line);
            if (!isset($parts[1], $parts[2])) {
                continue;
            }
            $mountPoint = rtrim($parts[1], '/') ?: '/';
            $fsType = strtolower($parts[2]);
            if ($mountPoint === '/') {
                continue;
            }
            if ($normalized === $mountPoint || str_starts_with($normalized.'/', $mountPoint.'/')) {
                if (strlen($mountPoint) > strlen($bestMount)) {
                    $bestMount = $mountPoint;
                    $bestFsType = $fsType;
                }
            }
        }

        return $bestMount !== '/' && !in_array($bestFsType, $ephemeralFsTypes, true);
    }
}
