<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class BackupRestoreService
{
    private const FORMAT_VERSION = 2;

    private const CIPHER = 'aes-256-gcm';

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
     * Create an authenticated, AES-256-GCM encrypted, point-in-time consistent
     * snapshot of all database tables and private files, then verify it.
     *
     * @return array{path:string,tables:int,rows:int,files:int,database_ciphertext_sha256:string,created_at:string,external_disk:?string}
     */
    public function backup(string $targetDir, ?string $encryptionKey = null, ?string $externalDisk = null): array
    {
        $this->assertNotPublicPath($targetDir);
        [$encKey, $macKey] = $this->deriveKeys($encryptionKey);

        File::ensureDirectoryExists($targetDir);
        $filesDir = $targetDir.DIRECTORY_SEPARATOR.'files';
        File::ensureDirectoryExists($filesDir);

        $tempPlainDb = $targetDir.DIRECTORY_SEPARATOR.'.tmp-db-'.bin2hex(random_bytes(8)).'.ndjson';
        $tableCounts = [];
        $totalRows = 0;
        $schemaMigrations = [];

        try {
            $driver = DB::getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
                // Ensure a single consistent point-in-time snapshot across all tables.
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            $handle = fopen($tempPlainDb, 'wb');
            if ($handle === false) {
                throw new RuntimeException('Gagal membuat berkas sementara untuk ekspor database.');
            }

            try {
                DB::transaction(function () use ($handle, &$tableCounts, &$totalRows, &$schemaMigrations): void {
                    if (Schema::hasTable('migrations')) {
                        $schemaMigrations = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
                    }

                    foreach (self::TABLES as $table) {
                        if (!Schema::hasTable($table)) {
                            continue;
                        }
                        $count = 0;
                        DB::table($table)->orderBy('id')->chunkById(500, function ($rows) use ($handle, $table, &$count, &$totalRows): void {
                            foreach ($rows as $row) {
                                $line = json_encode(
                                    ['table' => $table, 'row' => (array) $row],
                                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                                )."\n";
                                if (fwrite($handle, $line) === false) {
                                    throw new RuntimeException('Gagal menulis baris ekspor database.');
                                }
                                $count++;
                                $totalRows++;
                            }
                        }, 'id');
                        $tableCounts[$table] = $count;
                    }
                });
            } finally {
                fclose($handle);
            }

            $dbPlainHash = hash_file('sha256', $tempPlainDb);
            $encDbPath = $targetDir.DIRECTORY_SEPARATOR.'database.ndjson.enc';
            $this->encryptFile($tempPlainDb, $encDbPath, $encKey, 'database.ndjson');
            $dbCipherHash = hash_file('sha256', $encDbPath);
        } finally {
            if (File::isFile($tempPlainDb)) {
                File::delete($tempPlainDb);
            }
        }

        // Encrypt private files into the backup directory.
        $disk = PrivateStorage::disk();
        $fileManifest = [];
        foreach ($disk->allFiles() as $relativePath) {
            if (str_starts_with($relativePath, '.rt03-preflight/')) {
                continue;
            }
            $contents = $disk->get($relativePath);
            if ($contents === null) {
                continue;
            }
            $plainHash = hash('sha256', $contents);
            $encrypted = $this->encryptBytes($contents, $encKey, 'file:'.$relativePath);
            $dest = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath).'.enc';
            File::ensureDirectoryExists(dirname($dest));
            File::put($dest, $encrypted);
            $fileManifest[$relativePath] = [
                'size' => strlen($contents),
                'plaintext_sha256' => $plainHash,
                'ciphertext_sha256' => hash('sha256', $encrypted),
            ];
        }

        $createdAt = now()->toIso8601String();
        $manifest = [
            'version' => self::FORMAT_VERSION,
            'cipher' => self::CIPHER,
            'created_at' => $createdAt,
            'driver' => DB::getDriverName(),
            'private_disk' => PrivateStorage::diskName(),
            'schema_migrations' => $schemaMigrations,
            'database_plaintext_sha256' => $dbPlainHash,
            'database_ciphertext_sha256' => $dbCipherHash,
            'tables' => $tableCounts,
            'files' => $fileManifest,
        ];
        $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        File::put($targetDir.DIRECTORY_SEPARATOR.'manifest.json', $manifestJson);
        File::put($targetDir.DIRECTORY_SEPARATOR.'manifest.sig', hash_hmac('sha256', $manifestJson, $macKey));

        // Always verify immediately after creating the backup.
        $this->verify($targetDir, $encryptionKey);

        if ($externalDisk !== null && $externalDisk !== '') {
            $this->uploadToExternalDisk($targetDir, $externalDisk, basename($targetDir));
        }

        return [
            'path' => $targetDir,
            'tables' => count($tableCounts),
            'rows' => $totalRows,
            'files' => count($fileManifest),
            'database_ciphertext_sha256' => $dbCipherHash,
            'created_at' => $createdAt,
            'external_disk' => $externalDisk ?: null,
        ];
    }

    /**
     * Verify cryptographic authenticity (HMAC + AES-256-GCM), SHA-256 integrity,
     * and schema compatibility before any restore is attempted.
     *
     * @return array<string, mixed>
     */
    public function verify(string $backupDir, ?string $encryptionKey = null): array
    {
        [$encKey, $macKey] = $this->deriveKeys($encryptionKey);

        $manifestPath = $backupDir.DIRECTORY_SEPARATOR.'manifest.json';
        $sigPath = $backupDir.DIRECTORY_SEPARATOR.'manifest.sig';
        $encDbPath = $backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc';

        if (!File::isFile($manifestPath) || !File::isFile($sigPath) || !File::isFile($encDbPath)) {
            throw new RuntimeException('Backup tidak lengkap: manifest.json, manifest.sig, atau database.ndjson.enc tidak ditemukan.');
        }

        $manifestJson = File::get($manifestPath);
        $expectedSig = trim(File::get($sigPath));
        $actualSig = hash_hmac('sha256', $manifestJson, $macKey);
        if (!hash_equals($expectedSig, $actualSig)) {
            throw new RuntimeException('Autentikasi backup (HMAC manifest.sig) gagal. Backup telah dimodifikasi atau kunci enkripsi salah.');
        }

        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || (int) ($manifest['version'] ?? 0) !== self::FORMAT_VERSION) {
            throw new RuntimeException('Versi format backup tidak didukung.');
        }

        // Verify ciphertext SHA-256 and AES-256-GCM auth tag + plaintext SHA-256.
        $actualDbCipherHash = hash_file('sha256', $encDbPath);
        if (!hash_equals((string) ($manifest['database_ciphertext_sha256'] ?? ''), $actualDbCipherHash)) {
            throw new RuntimeException('Checksum ciphertext database.ndjson.enc tidak cocok.');
        }

        $tempPlain = $backupDir.DIRECTORY_SEPARATOR.'.verify-db-'.bin2hex(random_bytes(8)).'.ndjson';
        try {
            $this->decryptFile($encDbPath, $tempPlain, $encKey, 'database.ndjson');
            $actualDbPlainHash = hash_file('sha256', $tempPlain);
            if (!hash_equals((string) ($manifest['database_plaintext_sha256'] ?? ''), $actualDbPlainHash)) {
                throw new RuntimeException('Checksum plaintext database tidak cocok.');
            }
        } finally {
            if (File::isFile($tempPlain)) {
                File::delete($tempPlain);
            }
        }

        // Verify schema compatibility against currently executed migrations.
        $this->assertSchemaCompatible($manifest['schema_migrations'] ?? []);

        // Verify every encrypted private file (ciphertext SHA-256, GCM auth tag, plaintext SHA-256).
        $filesDir = $backupDir.DIRECTORY_SEPARATOR.'files';
        foreach (($manifest['files'] ?? []) as $relativePath => $meta) {
            if (str_contains((string) $relativePath, '..')) {
                throw new RuntimeException('Path file backup tidak valid: '.$relativePath);
            }
            $source = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath).'.enc';
            if (!File::isFile($source)) {
                throw new RuntimeException('File privat terenkripsi hilang di backup: '.$relativePath);
            }
            $ciphertext = File::get($source);
            if (!hash_equals((string) ($meta['ciphertext_sha256'] ?? ''), hash('sha256', $ciphertext))) {
                throw new RuntimeException('Checksum ciphertext file backup tidak cocok: '.$relativePath);
            }
            $plaintext = $this->decryptBytes($ciphertext, $encKey, 'file:'.$relativePath);
            if (!hash_equals((string) ($meta['plaintext_sha256'] ?? ''), hash('sha256', $plaintext))) {
                throw new RuntimeException('Checksum plaintext file backup tidak cocok: '.$relativePath);
            }
        }

        return $manifest;
    }

    /**
     * Atomically restore a verified, authenticated backup.
     *
     * Any failure during pre-validation or database insertion rolls back the entire
     * database transaction so no partial/empty state is left behind.
     *
     * @param  Closure(string):void|null  $beforeTableRestore  Optional hook for failure-injection tests.
     * @return array{tables:int,rows:int,files:int}
     */
    public function restore(string $backupDir, ?string $encryptionKey = null, ?Closure $beforeTableRestore = null): array
    {
        $manifest = $this->verify($backupDir, $encryptionKey);
        [$encKey] = $this->deriveKeys($encryptionKey);

        $stagingDir = storage_path('framework/testing/rt03-restore-stage-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($stagingDir);

        try {
            // 1. Decrypt database NDJSON and validate every table + column BEFORE touching live DB.
            $plainDbPath = $stagingDir.DIRECTORY_SEPARATOR.'database.ndjson';
            $this->decryptFile($backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc', $plainDbPath, $encKey, 'database.ndjson');
            $this->validateNdjsonAgainstSchema($plainDbPath);

            // 2. Decrypt and stage every private file BEFORE touching live DB or live storage.
            $stagedFiles = [];
            $filesDir = $backupDir.DIRECTORY_SEPARATOR.'files';
            foreach (($manifest['files'] ?? []) as $relativePath => $meta) {
                $source = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath).'.enc';
                $plaintext = $this->decryptBytes(File::get($source), $encKey, 'file:'.$relativePath);
                $stageTarget = $stagingDir.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath);
                File::ensureDirectoryExists(dirname($stageTarget));
                File::put($stageTarget, $plaintext);
                $stagedFiles[(string) $relativePath] = $stageTarget;
            }

            // 3. Atomic transactional database replace.
            // On both SQLite and MySQL 8 InnoDB, DML (DELETE + INSERT) inside DB::transaction()
            // rolls back completely on any exception.
            $restoredRows = 0;
            $restoredTables = [];

            Schema::disableForeignKeyConstraints();
            try {
                DB::transaction(function () use ($plainDbPath, $beforeTableRestore, &$restoredRows, &$restoredTables): void {
                    foreach (array_reverse(self::TABLES) as $table) {
                        if (Schema::hasTable($table)) {
                            DB::table($table)->delete();
                        }
                    }

                    $handle = fopen($plainDbPath, 'rb');
                    if ($handle === false) {
                        throw new RuntimeException('Gagal membuka berkas database terdekripsi.');
                    }

                    try {
                        $currentTable = null;
                        $batch = [];

                        while (($line = fgets($handle)) !== false) {
                            $trimmed = trim($line);
                            if ($trimmed === '') {
                                continue;
                            }
                            $entry = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                            $table = (string) $entry['table'];
                            $row = (array) $entry['row'];

                            if ($currentTable !== null && $currentTable !== $table) {
                                $this->flushRestoreBatch($currentTable, $batch, $beforeTableRestore, $restoredRows, $restoredTables);
                                $batch = [];
                            }
                            $currentTable = $table;
                            $batch[] = $row;

                            if (count($batch) >= 200) {
                                $this->flushRestoreBatch($currentTable, $batch, $beforeTableRestore, $restoredRows, $restoredTables);
                                $batch = [];
                            }
                        }

                        if ($currentTable !== null && $batch !== []) {
                            $this->flushRestoreBatch($currentTable, $batch, $beforeTableRestore, $restoredRows, $restoredTables);
                        }
                    } finally {
                        fclose($handle);
                    }
                });
            } finally {
                Schema::enableForeignKeyConstraints();
            }

            // 4. Commit staged private files ONLY after the DB transaction has committed.
            $disk = PrivateStorage::disk();
            $restoredFiles = 0;
            foreach ($stagedFiles as $relativePath => $stageTarget) {
                if (!$disk->put($relativePath, File::get($stageTarget))) {
                    throw new RuntimeException('Gagal menulis file privat saat restore: '.$relativePath);
                }
                $restoredFiles++;
            }

            Workspace::forgetPeriodCache();
            Access::forgetMembershipsCache();

            return [
                'tables' => count($restoredTables),
                'rows' => $restoredRows,
                'files' => $restoredFiles,
            ];
        } finally {
            File::deleteDirectory($stagingDir);
        }
    }

    /**
     * Upload a verified local encrypted backup directory to a separate Laravel disk.
     */
    public function uploadToExternalDisk(string $backupDir, string $diskName, string $remotePrefix): void
    {
        $disk = Storage::disk($diskName);
        $baseLen = strlen(rtrim($backupDir, '/\\')) + 1;

        foreach (File::allFiles($backupDir) as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), $baseLen));
            $remotePath = trim($remotePrefix, '/').'/'.$rel;
            if (!$disk->put($remotePath, File::get($file->getPathname()))) {
                throw new RuntimeException("Gagal mengunggah berkas backup '{$rel}' ke disk eksternal '{$diskName}'.");
            }
        }
    }

    /**
     * Download an encrypted backup snapshot from an external Laravel disk into a local directory.
     */
    public function downloadFromExternalDisk(string $diskName, string $remotePrefix, string $targetDir): string
    {
        $this->assertNotPublicPath($targetDir);
        $disk = Storage::disk($diskName);
        $prefix = trim($remotePrefix, '/');
        $files = $disk->allFiles($prefix);
        if ($files === []) {
            throw new RuntimeException("Snapshot backup '{$prefix}' tidak ditemukan pada disk eksternal '{$diskName}'.");
        }

        File::ensureDirectoryExists($targetDir);
        foreach ($files as $remotePath) {
            $relative = ltrim(substr($remotePath, strlen($prefix)), '/');
            if (str_contains($relative, '..')) {
                throw new RuntimeException('Path backup eksternal tidak valid: '.$relative);
            }
            $contents = $disk->get($remotePath);
            if ($contents === null) {
                throw new RuntimeException('Gagal mengunduh berkas backup eksternal: '.$remotePath);
            }
            $localPath = $targetDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            File::ensureDirectoryExists(dirname($localPath));
            File::put($localPath, $contents);
        }

        return $targetDir;
    }

    /**
     * Enforce retention policy by keeping only the latest N rt03-* backup directories.
     */
    public function pruneRetention(string $parentDir, int $keepLatest = 14): int
    {
        if ($keepLatest < 1 || !File::isDirectory($parentDir)) {
            return 0;
        }
        $dirs = collect(File::directories($parentDir))
            ->filter(fn (string $d) => str_starts_with(basename($d), 'rt03-'))
            ->sortDesc()
            ->values();

        $deleted = 0;
        foreach ($dirs->slice($keepLatest) as $oldDir) {
            if (File::deleteDirectory($oldDir)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param  array<int, array<string, mixed>>  $batch
     * @param  array<string, bool>  $restoredTables
     */
    private function flushRestoreBatch(
        string $table,
        array $batch,
        ?Closure $beforeTableRestore,
        int &$restoredRows,
        array &$restoredTables
    ): void {
        if ($beforeTableRestore !== null && !isset($restoredTables[$table])) {
            $beforeTableRestore($table);
        }
        DB::table($table)->insert($batch);
        $restoredTables[$table] = true;
        $restoredRows += count($batch);
    }

    /**
     * @param  array<int, string>  $backupMigrations
     */
    private function assertSchemaCompatible(array $backupMigrations): void
    {
        if (!Schema::hasTable('migrations')) {
            return;
        }
        $currentMigrations = DB::table('migrations')->pluck('migration')->all();
        $missing = array_diff($backupMigrations, $currentMigrations);
        if ($missing !== []) {
            throw new RuntimeException(
                'Skema database saat ini belum kompatibel dengan backup. Migrasi yang belum dijalankan: '.implode(', ', $missing)
            );
        }
    }

    private function validateNdjsonAgainstSchema(string $plainDbPath): void
    {
        $allowedTables = array_flip(self::TABLES);
        $columnCache = [];

        $handle = fopen($plainDbPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Gagal membaca berkas NDJSON untuk validasi skema.');
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $entry = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($entry) || !isset($entry['table'], $entry['row']) || !is_array($entry['row'])) {
                    throw new RuntimeException('Format baris NDJSON backup tidak valid.');
                }
                $table = (string) $entry['table'];
                if (!isset($allowedTables[$table]) || !Schema::hasTable($table)) {
                    throw new RuntimeException("Tabel '{$table}' dalam backup tidak dikenal atau tidak tersedia pada skema aktif.");
                }
                if (!isset($columnCache[$table])) {
                    $columnCache[$table] = array_flip(Schema::getColumnListing($table));
                }
                foreach (array_keys($entry['row']) as $column) {
                    if (!isset($columnCache[$table][$column])) {
                        throw new RuntimeException("Kolom '{$table}.{$column}' dalam backup tidak ada pada skema aktif.");
                    }
                }
            }
        } finally {
            fclose($handle);
        }
    }

    private function assertNotPublicPath(string $path): void
    {
        $normalized = str_replace('\\', '/', rtrim($path, '/\\'));
        $publicNorm = str_replace('\\', '/', rtrim(public_path(), '/\\'));
        if ($normalized === $publicNorm || str_starts_with($normalized.'/', $publicNorm.'/')) {
            throw new RuntimeException('Backup dilarang disimpan di dalam direktori public/.');
        }
    }

    /**
     * Derive separate encryption and HMAC keys from the configured backup master key.
     *
     * @return array{0:string,1:string}
     */
    private function deriveKeys(?string $overrideKey = null): array
    {
        $raw = $overrideKey ?? (string) config('filesystems.backup_encryption_key', '');
        if ($raw === '') {
            throw new RuntimeException(
                'RT03_BACKUP_ENCRYPTION_KEY wajib diisi untuk enkripsi & autentikasi backup data pribadi dan keuangan.'
            );
        }
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if ($decoded === false) {
                throw new RuntimeException('Format base64 pada RT03_BACKUP_ENCRYPTION_KEY tidak valid.');
            }
            $master = $decoded;
        } else {
            $master = $raw;
        }
        if (strlen($master) < 32) {
            throw new RuntimeException('RT03_BACKUP_ENCRYPTION_KEY harus minimal 32 byte (gunakan: base64:$(openssl rand -base64 32)).');
        }

        return [
            hash_hkdf('sha256', $master, 32, 'rt03-backup-aes-256-gcm'),
            hash_hkdf('sha256', $master, 32, 'rt03-backup-manifest-hmac'),
        ];
    }

    private function encryptBytes(string $plaintext, string $key, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Enkripsi AES-256-GCM gagal.');
        }

        return $iv.$tag.$ciphertext;
    }

    private function decryptBytes(string $payload, string $key, string $aad): string
    {
        if (strlen($payload) < 28) {
            throw new RuntimeException('Payload terenkripsi rusak atau terlalu pendek.');
        }
        $iv = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $ciphertext = substr($payload, 28);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if ($plaintext === false) {
            throw new RuntimeException('Dekripsi / autentikasi AES-256-GCM gagal (data diubah atau kunci salah).');
        }

        return $plaintext;
    }

    private function encryptFile(string $sourcePath, string $destPath, string $key, string $aad): void
    {
        $encrypted = $this->encryptBytes(File::get($sourcePath), $key, $aad);
        File::put($destPath, $encrypted);
    }

    private function decryptFile(string $sourcePath, string $destPath, string $key, string $aad): void
    {
        $plaintext = $this->decryptBytes(File::get($sourcePath), $key, $aad);
        File::put($destPath, $plaintext);
    }
}
