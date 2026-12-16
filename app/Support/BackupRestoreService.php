<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class BackupRestoreService
{
    /**
     * Application tables in parent-before-child foreign key order.
     */
    private const TABLES = [
        'users',
        'event_periods',
        'divisions',
        'committee_members',
        'sop_guides',
        'tasks',
        'task_updates',
        'division_notes',
        'mentor_feedback',
        'documents',
        'budgets',
        'expense_requests',
        'financial_transactions',
        'competitions',
        'participants',
        'competition_registrations',
        'competition_results',
        'event_schedules',
        'announcements',
        'prizes',
        'prize_distributions',
        'inventory_items',
        'inventory_movements',
        'gallery_items',
        'activity_logs',
    ];

    /**
     * Create a checksum-verified snapshot of all database tables and private files.
     *
     * @return array{path:string,tables:int,rows:int,files:int,database_sha256:string,created_at:string}
     */
    public function backup(string $targetDir): array
    {
        File::ensureDirectoryExists($targetDir);
        $filesDir = $targetDir.DIRECTORY_SEPARATOR.'files';
        File::ensureDirectoryExists($filesDir);

        $data = [];
        $totalRows = 0;
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $rows = DB::table($table)->orderBy('id')->get()
                ->map(fn ($row) => (array) $row)->all();
            $data[$table] = $rows;
            $totalRows += count($rows);
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $dbPath = $targetDir.DIRECTORY_SEPARATOR.'database.json';
        File::put($dbPath, $json);
        $dbHash = hash_file('sha256', $dbPath);

        $disk = PrivateStorage::disk();
        $fileManifest = [];
        foreach ($disk->allFiles() as $relativePath) {
            $contents = $disk->get($relativePath);
            if ($contents === null) {
                continue;
            }
            $dest = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
            File::ensureDirectoryExists(dirname($dest));
            File::put($dest, $contents);
            $fileManifest[$relativePath] = [
                'size' => strlen($contents),
                'sha256' => hash('sha256', $contents),
            ];
        }

        $createdAt = now()->toIso8601String();
        $manifest = [
            'version' => 1,
            'created_at' => $createdAt,
            'driver' => DB::getDriverName(),
            'private_disk' => PrivateStorage::diskName(),
            'database_sha256' => $dbHash,
            'tables' => array_map('count', $data),
            'files' => $fileManifest,
        ];
        File::put(
            $targetDir.DIRECTORY_SEPARATOR.'manifest.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );

        return [
            'path' => $targetDir,
            'tables' => count($data),
            'rows' => $totalRows,
            'files' => count($fileManifest),
            'database_sha256' => $dbHash,
            'created_at' => $createdAt,
        ];
    }

    /**
     * Verify backup integrity (manifest, database SHA-256, and every file SHA-256).
     *
     * @return array<string, mixed>
     */
    public function verify(string $backupDir): array
    {
        $manifestPath = $backupDir.DIRECTORY_SEPARATOR.'manifest.json';
        $dbPath = $backupDir.DIRECTORY_SEPARATOR.'database.json';
        if (!File::isFile($manifestPath) || !File::isFile($dbPath)) {
            throw new RuntimeException('Backup tidak lengkap: manifest.json atau database.json tidak ditemukan.');
        }

        $manifest = json_decode(File::get($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $actualDbHash = hash_file('sha256', $dbPath);
        if (!is_array($manifest) || !hash_equals((string) ($manifest['database_sha256'] ?? ''), $actualDbHash)) {
            throw new RuntimeException('Checksum database.json tidak cocok. Backup kemungkinan rusak.');
        }

        $filesDir = $backupDir.DIRECTORY_SEPARATOR.'files';
        foreach (($manifest['files'] ?? []) as $relativePath => $meta) {
            if (str_contains((string) $relativePath, '..')) {
                throw new RuntimeException('Path file backup tidak valid: '.$relativePath);
            }
            $source = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath);
            if (!File::isFile($source)) {
                throw new RuntimeException('File privat hilang di dalam backup: '.$relativePath);
            }
            $actualHash = hash_file('sha256', $source);
            if (!hash_equals((string) ($meta['sha256'] ?? ''), $actualHash)) {
                throw new RuntimeException('Checksum file backup tidak cocok: '.$relativePath);
            }
        }

        return $manifest;
    }

    /**
     * Restore a verified backup into the active database and private storage disk.
     *
     * @return array{tables:int,rows:int,files:int}
     */
    public function restore(string $backupDir): array
    {
        $manifest = $this->verify($backupDir);
        $data = json_decode(File::get($backupDir.DIRECTORY_SEPARATOR.'database.json'), true, 512, JSON_THROW_ON_ERROR);

        $restoredTables = 0;
        $restoredRows = 0;

        Schema::disableForeignKeyConstraints();
        try {
            // Delete children before parents to stay safe across engines.
            foreach (array_reverse(self::TABLES) as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }

            foreach (self::TABLES as $table) {
                if (!isset($data[$table]) || !Schema::hasTable($table)) {
                    continue;
                }
                $rows = $data[$table];
                foreach (array_chunk($rows, 200) as $chunk) {
                    if ($chunk !== []) {
                        DB::table($table)->insert($chunk);
                    }
                }
                $restoredTables++;
                $restoredRows += count($rows);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $disk = PrivateStorage::disk();
        $filesDir = $backupDir.DIRECTORY_SEPARATOR.'files';
        $restoredFiles = 0;
        foreach (($manifest['files'] ?? []) as $relativePath => $meta) {
            $source = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath);
            $disk->put((string) $relativePath, File::get($source));
            $restoredFiles++;
        }

        Workspace::forgetPeriodCache();
        Access::forgetMembershipsCache();

        return [
            'tables' => $restoredTables,
            'rows' => $restoredRows,
            'files' => $restoredFiles,
        ];
    }
}
