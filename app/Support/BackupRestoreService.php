<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class BackupRestoreService
{
    private const FORMAT_VERSION = 3;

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
     * Database columns referencing private uploaded files.
     *
     * @var array<string, string>
     */
    private const FILE_REFERENCE_COLUMNS = [
        'users' => 'avatar_path',
        'documents' => 'file_path',
        'financial_transactions' => 'proof_file',
        'gallery_items' => 'file_path',
    ];

    /**
     * Create a zero-plaintext-on-disk, framed AES-256-GCM encrypted, HMAC-SHA256
     * authenticated, point-in-time consistent snapshot of DB + referenced private files.
     *
     * @param  Closure(string):void|null  $beforeFileBackup  Optional test hook fired before reading each file.
     * @param  Closure(string):void|null  $beforeExternalFileUpload  Optional test hook fired before uploading each remote file.
     * @return array{path:string,tables:int,rows:int,files:int,database_ciphertext_sha256:string,created_at:string,external_disk:?string,external_verified:bool}
     */
    public function backup(
        string $targetDir,
        ?string $encryptionKey = null,
        ?string $externalDisk = null,
        ?Closure $beforeFileBackup = null,
        ?Closure $beforeExternalFileUpload = null
    ): array {
        $this->assertNotPublicPath($targetDir);
        [$encKey, $macKey] = $this->deriveKeys($encryptionKey);

        File::ensureDirectoryExists($targetDir, 0700);
        @chmod($targetDir, 0700);
        $filesDir = $targetDir.DIRECTORY_SEPARATOR.'files';
        File::ensureDirectoryExists($filesDir, 0700);

        $encDbPath = $targetDir.DIRECTORY_SEPARATOR.'database.ndjson.enc';
        $tableCounts = [];
        $totalRows = 0;
        $schemaMigrations = [];
        $referencedFiles = [];
        $chunkCount = 0;
        $plainHasher = hash_init('sha256');

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        $encHandle = fopen($encDbPath, 'wb');
        if ($encHandle === false) {
            throw new RuntimeException('Gagal membuat berkas backup database terenkripsi.');
        }

        try {
            DB::transaction(function () use (
                $encHandle,
                $encKey,
                $plainHasher,
                &$tableCounts,
                &$totalRows,
                &$schemaMigrations,
                &$referencedFiles,
                &$chunkCount
            ): void {
                if (Schema::hasTable('migrations')) {
                    $schemaMigrations = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
                }

                foreach (self::TABLES as $table) {
                    if (!Schema::hasTable($table)) {
                        continue;
                    }
                    $count = 0;
                    $fileColumn = self::FILE_REFERENCE_COLUMNS[$table] ?? null;

                    DB::table($table)->orderBy('id')->chunkById(500, function ($rows) use (
                        $encHandle,
                        $encKey,
                        $plainHasher,
                        $table,
                        $fileColumn,
                        &$count,
                        &$totalRows,
                        &$referencedFiles,
                        &$chunkCount
                    ): void {
                        $chunkPlain = '';
                        foreach ($rows as $row) {
                            $arr = (array) $row;
                            if ($fileColumn !== null && !empty($arr[$fileColumn])) {
                                $referencedFiles[(string) $arr[$fileColumn]] = true;
                            }
                            $chunkPlain .= json_encode(
                                ['table' => $table, 'row' => $arr],
                                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                            )."\n";
                            $count++;
                            $totalRows++;
                        }

                        if ($chunkPlain !== '') {
                            hash_update($plainHasher, $chunkPlain);
                            $encryptedChunk = $this->encryptBytes(
                                $chunkPlain,
                                $encKey,
                                'database.ndjson:chunk:'.$chunkCount
                            );
                            $frame = pack('N', strlen($encryptedChunk)).$encryptedChunk;
                            if (fwrite($encHandle, $frame) === false) {
                                throw new RuntimeException('Gagal menulis frame database terenkripsi.');
                            }
                            $chunkCount++;
                        }
                    }, 'id');

                    $tableCounts[$table] = $count;
                }
            });
        } catch (\Throwable $e) {
            fclose($encHandle);
            File::delete($encDbPath);
            throw $e;
        }
        fclose($encHandle);
        @chmod($encDbPath, 0600);

        $dbPlainHash = hash_final($plainHasher);
        $dbCipherHash = hash_file('sha256', $encDbPath);

        // Encrypt ONLY files referenced by the DB snapshot (ensures DB <-> file consistency).
        // Concurrent uploads after the snapshot are ignored; deleted referenced files fail closed.
        $disk = PrivateStorage::disk();
        $fileManifest = [];
        $sortedPaths = array_keys($referencedFiles);
        sort($sortedPaths);

        foreach ($sortedPaths as $relativePath) {
            if (str_contains($relativePath, '..')) {
                throw new RuntimeException('Referensi file tidak valid di database: '.$relativePath);
            }
            if ($beforeFileBackup !== null) {
                $beforeFileBackup($relativePath);
            }
            if (!$disk->exists($relativePath)) {
                throw new RuntimeException(
                    "Inkonsistensi backup: berkas privat '{$relativePath}' direferensikan database tetapi tidak ditemukan di storage (kemungkinan terhapus saat backup berjalan)."
                );
            }
            $contents = $disk->get($relativePath);
            if ($contents === null) {
                throw new RuntimeException("Gagal membaca berkas privat '{$relativePath}' saat backup.");
            }

            $plainHash = hash('sha256', $contents);
            $encrypted = $this->encryptBytes($contents, $encKey, 'file:'.$relativePath);
            $dest = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath).'.enc';
            File::ensureDirectoryExists(dirname($dest), 0700);
            File::put($dest, $encrypted);
            @chmod($dest, 0600);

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
            'database_chunks' => $chunkCount,
            'database_plaintext_sha256' => $dbPlainHash,
            'database_ciphertext_sha256' => $dbCipherHash,
            'tables' => $tableCounts,
            'files' => $fileManifest,
        ];
        $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        File::put($targetDir.DIRECTORY_SEPARATOR.'manifest.json', $manifestJson);
        @chmod($targetDir.DIRECTORY_SEPARATOR.'manifest.json', 0600);
        File::put($targetDir.DIRECTORY_SEPARATOR.'manifest.sig', hash_hmac('sha256', $manifestJson, $macKey));
        @chmod($targetDir.DIRECTORY_SEPARATOR.'manifest.sig', 0600);

        // Verify local encrypted snapshot immediately.
        $this->verify($targetDir, $encryptionKey);

        $externalVerified = false;
        if ($externalDisk !== null && $externalDisk !== '') {
            $remotePrefix = basename($targetDir);
            $this->uploadToExternalDisk($targetDir, $externalDisk, $remotePrefix, $beforeExternalFileUpload);

            // Re-download from external disk into isolated temp dir and verify end-to-end integrity.
            $reverifyDir = $this->makeRestrictedTempDir('rt03-reverify');
            try {
                $this->downloadFromExternalDisk($externalDisk, $remotePrefix, $reverifyDir);
                $this->verify($reverifyDir, $encryptionKey);
                $externalVerified = true;
            } finally {
                File::deleteDirectory($reverifyDir);
            }
        }

        return [
            'path' => $targetDir,
            'tables' => count($tableCounts),
            'rows' => $totalRows,
            'files' => count($fileManifest),
            'database_ciphertext_sha256' => $dbCipherHash,
            'created_at' => $createdAt,
            'external_disk' => $externalDisk ?: null,
            'external_verified' => $externalVerified,
        ];
    }

    /**
     * Verify HMAC-SHA256 authenticity, framed AES-256-GCM decryption, SHA-256 checksums,
     * schema compatibility, and column validity without writing any plaintext to disk.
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

        $actualDbCipherHash = hash_file('sha256', $encDbPath);
        if (!hash_equals((string) ($manifest['database_ciphertext_sha256'] ?? ''), $actualDbCipherHash)) {
            throw new RuntimeException('Checksum ciphertext database.ndjson.enc tidak cocok.');
        }

        // Verify schema migrations before decrypting rows.
        $this->assertSchemaCompatible($manifest['schema_migrations'] ?? []);

        // Stream-decrypt & validate every chunk, plaintext SHA-256, table name, and column.
        $allowedTables = array_flip(self::TABLES);
        $columnCache = [];
        $plainHasher = hash_init('sha256');
        $chunksRead = 0;

        $this->forEachDecryptedDbChunk($encDbPath, $encKey, function (string $chunkPlain) use (
            $plainHasher,
            $allowedTables,
            &$columnCache,
            &$chunksRead
        ): void {
            hash_update($plainHasher, $chunkPlain);
            $chunksRead++;

            foreach (explode("\n", $chunkPlain) as $line) {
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
        });

        if ($chunksRead !== (int) ($manifest['database_chunks'] ?? -1)) {
            throw new RuntimeException('Jumlah chunk terenkripsi database tidak cocok dengan manifest.');
        }
        if (!hash_equals((string) ($manifest['database_plaintext_sha256'] ?? ''), hash_final($plainHasher))) {
            throw new RuntimeException('Checksum plaintext database tidak cocok.');
        }

        // Verify every encrypted private file in memory (ciphertext SHA-256 + GCM tag + plaintext SHA-256).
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
     * Two-phase restore with pre-restore snapshot, disk/storage pre-check,
     * auditable journal, atomic DB transaction, controlled file promotion,
     * and compensating rollback if file promotion fails after DB commit.
     *
     * @param  Closure(string):void|null  $beforeTableRestore  Optional hook before inserting each table.
     * @param  Closure(string):void|null  $beforeFilePromote   Optional hook before writing each file after DB commit.
     * @return array{tables:int,rows:int,files:int,journal_path:string,pre_restore_snapshot:string}
     */
    public function restore(
        string $backupDir,
        ?string $encryptionKey = null,
        ?Closure $beforeTableRestore = null,
        ?Closure $beforeFilePromote = null
    ): array {
        $lock = Cache::lock('rt03:restore-exclusive-lock', 600);
        if (!$lock->get()) {
            throw new RestoreException('Proses restore lain sedang berjalan. Tunggu hingga selesai.');
        }

        $recoveryRoot = PrivateStorage::recoveryRoot();
        $journalDir = $recoveryRoot.DIRECTORY_SEPARATOR.'journals';
        $preSnapshotsRoot = $recoveryRoot.DIRECTORY_SEPARATOR.'pre-restore-snapshots';
        File::ensureDirectoryExists($journalDir, 0700);
        File::ensureDirectoryExists($preSnapshotsRoot, 0700);
        @chmod($recoveryRoot, 0700);
        @chmod($journalDir, 0700);
        @chmod($preSnapshotsRoot, 0700);

        $restoreId = 'restore-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4));
        $journalPath = $journalDir.DIRECTORY_SEPARATOR.$restoreId.'.json';
        $preRestoreDir = $preSnapshotsRoot.DIRECTORY_SEPARATOR.'rt03-pre-'.$restoreId;

        Cache::put('rt03:restore_in_progress', true, 600);
        $keepRecoveryFlag = false;

        $writeJournal = function (string $status, array $extra = []) use ($journalPath, $restoreId, $backupDir, $preRestoreDir): void {
            $payload = array_merge([
                'restore_id' => $restoreId,
                'backup_dir' => $backupDir,
                'pre_restore_snapshot' => $preRestoreDir,
                'status' => $status,
                'updated_at' => now()->toIso8601String(),
            ], $extra);
            $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            // Atomic write-then-rename so a crash mid-write never leaves a torn JSON journal.
            $tmpPath = $journalPath.'.tmp.'.bin2hex(random_bytes(4));
            File::put($tmpPath, $encoded);
            @chmod($tmpPath, 0600);
            if (!@rename($tmpPath, $journalPath)) {
                File::delete($tmpPath);
                throw new RuntimeException('Gagal menulis jurnal recovery secara atomik.');
            }
            @chmod($journalPath, 0600);

            // Mirror journal to external backup disk when configured (important for S3/R2 setups).
            $externalDisk = (string) config('filesystems.backup_disk', '');
            if ($externalDisk !== '') {
                try {
                    Storage::disk($externalDisk)->put('.rt03-recovery-journals/'.$restoreId.'.json', $encoded);
                } catch (\Throwable) {
                    // Local persistent journal remains authoritative; external mirror is best-effort.
                }
            }
        };

        try {
            $writeJournal('verifying');

            // 1. Full pre-verification (HMAC, GCM, SHA-256, schema, columns, all files).
            $manifest = $this->verify($backupDir, $encryptionKey);
            [$encKey] = $this->deriveKeys($encryptionKey);

            // 2. Check free disk space and private storage write access BEFORE mutating anything.
            $requiredBytes = (int) collect($manifest['files'] ?? [])->sum('size')
                + (int) File::size($backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc') * 2;
            $freeBytes = @disk_free_space(storage_path('app'));
            if ($freeBytes !== false && $requiredBytes > 0 && $freeBytes < ($requiredBytes + 1024 * 1024)) {
                throw new RestoreException(
                    'Ruang disk tidak mencukupi untuk menjalankan restore secara aman.',
                    RestoreException::STATE_UNTOUCHED,
                    null,
                    $journalPath
                );
            }

            $disk = PrivateStorage::disk();
            $probe = '.rt03-preflight/restore-probe-'.bin2hex(random_bytes(6)).'.tmp';
            if (!$disk->put($probe, 'ok')) {
                throw new RestoreException(
                    'Private storage tidak dapat ditulisi. Restore dibatalkan sebelum menyentuh database.',
                    RestoreException::STATE_UNTOUCHED,
                    null,
                    $journalPath
                );
            }
            $disk->delete($probe);

            // 3. Capture encrypted pre-restore snapshot of current live state on persistent
            // recovery storage (and mirror to external backup disk when configured).
            $writeJournal('pre_backup_running');
            $externalDisk = (string) config('filesystems.backup_disk', '');
            $this->backup($preRestoreDir, $encryptionKey, $externalDisk !== '' ? $externalDisk : null);
            $writeJournal('pre_backup_done');

            // 4. Phase A: Atomic database transaction.
            $writeJournal('db_committing');
            $encDbPath = $backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc';
            try {
                [$restoredTables, $restoredRows] = $this->restoreDatabaseAtomically($encDbPath, $encKey, $beforeTableRestore);
            } catch (\Throwable $dbError) {
                $writeJournal('db_rolled_back', ['error' => $dbError->getMessage()]);
                throw new RestoreException(
                    'Restore database gagal dan seluruh transaksi SQL telah di-rollback. Data lama tetap utuh: '.$dbError->getMessage(),
                    RestoreException::STATE_DB_ROLLED_BACK,
                    $preRestoreDir,
                    $journalPath,
                    $dbError
                );
            }

            $writeJournal('db_committed', ['tables' => $restoredTables, 'rows' => $restoredRows]);

            // 5. Phase B: Controlled private file promotion after DB commit.
            // Because SQL transactions cannot wrap filesystem/object-store writes,
            // any failure here triggers an explicit compensating rollback of BOTH files and DB
            // from $preRestoreDir.
            $writeJournal('files_promoting');
            $filesDir = $backupDir.DIRECTORY_SEPARATOR.'files';
            $targetFilePaths = array_keys($manifest['files'] ?? []);
            $restoredFiles = 0;

            try {
                foreach ($targetFilePaths as $relativePath) {
                    if ($beforeFilePromote !== null) {
                        $beforeFilePromote((string) $relativePath);
                    }
                    $source = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath).'.enc';
                    $plaintext = $this->decryptBytes(File::get($source), $encKey, 'file:'.$relativePath);
                    if (!$disk->put((string) $relativePath, $plaintext)) {
                        throw new RuntimeException('Gagal menulis file privat ke storage: '.$relativePath);
                    }
                    $restoredFiles++;
                }

                // Remove obsolete private files not present in the restored snapshot.
                $targetLookup = array_flip($targetFilePaths);
                foreach ($disk->allFiles() as $existingPath) {
                    if (PrivateStorage::isInternalMetadataPath($existingPath)) {
                        continue;
                    }
                    if (!isset($targetLookup[$existingPath])) {
                        $disk->delete($existingPath);
                    }
                }
            } catch (\Throwable $fileError) {
                $writeJournal('files_failed_compensating', ['error' => $fileError->getMessage()]);

                try {
                    $this->compensateFromPreRestoreSnapshot($preRestoreDir, $encryptionKey);
                    $writeJournal('compensated_rolled_back', ['error' => $fileError->getMessage()]);

                    throw new RestoreException(
                        'Penulisan file privat gagal setelah DB commit ('.$fileError->getMessage().'). Compensating rollback DB dan file ke snapshot pra-restore BERHASIL dijalankan.',
                        RestoreException::STATE_COMPENSATED_ROLLED_BACK,
                        $preRestoreDir,
                        $journalPath,
                        $fileError
                    );
                } catch (RestoreException $re) {
                    throw $re;
                } catch (\Throwable $compensationError) {
                    $keepRecoveryFlag = true;
                    $writeJournal('requires_manual_recovery', [
                        'file_error' => $fileError->getMessage(),
                        'compensation_error' => $compensationError->getMessage(),
                    ]);

                    throw new RestoreException(
                        'KRITIS: Penulisan file gagal setelah DB commit DAN compensating rollback gagal ('.$compensationError->getMessage().'). Sistem tetap dalam maintenance mode; pulihkan manual dari snapshot pra-restore: '.$preRestoreDir,
                        RestoreException::STATE_INCONSISTENT_REQUIRES_RECOVERY,
                        $preRestoreDir,
                        $journalPath,
                        $fileError
                    );
                }
            }

            $writeJournal('completed', [
                'tables' => $restoredTables,
                'rows' => $restoredRows,
                'files' => $restoredFiles,
            ]);

            // Mark any prior interrupted journals as resolved once a clean restore finishes.
            $this->markPriorInterruptedJournalsResolved($restoreId);

            Workspace::forgetPeriodCache();
            Access::forgetMembershipsCache();

            return [
                'tables' => $restoredTables,
                'rows' => $restoredRows,
                'files' => $restoredFiles,
                'journal_path' => $journalPath,
                'pre_restore_snapshot' => $preRestoreDir,
            ];
        } finally {
            if (!$keepRecoveryFlag) {
                Cache::forget('rt03:restore_in_progress');
            }
            $lock->release();
        }
    }

    /**
     * Detect restore journals left in a post-DB-commit interrupted or unresolved state
     * (e.g., container killed/restarted mid-file-promotion).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function unresolvedRecoveryJournals(): array
    {
        $journalDir = PrivateStorage::recoveryRoot().DIRECTORY_SEPARATOR.'journals';
        if (!File::isDirectory($journalDir)) {
            return [];
        }

        $blockingStatuses = [
            'db_committing',
            'db_committed',
            'files_promoting',
            'files_failed_compensating',
            'requires_manual_recovery',
        ];

        $unresolved = [];
        foreach (File::files($journalDir) as $file) {
            if ($file->getExtension() !== 'json') {
                continue;
            }
            $raw = (string) File::get($file->getPathname());
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || !isset($decoded['status']) || !is_string($decoded['status'])) {
                // Fail closed: a torn/corrupt journal has unknown transaction outcome.
                $unresolved[] = [
                    'restore_id' => $file->getFilenameWithoutExtension(),
                    'status' => 'corrupt_journal_unknown_state',
                    'journal_path' => $file->getPathname(),
                ];
                continue;
            }
            if (in_array($decoded['status'], $blockingStatuses, true)) {
                $decoded['journal_path'] = $file->getPathname();
                $unresolved[] = $decoded;
            }
        }

        return $unresolved;
    }

    public static function hasUnresolvedRecovery(): bool
    {
        return self::unresolvedRecoveryJournals() !== [];
    }

    private function markPriorInterruptedJournalsResolved(string $resolvedByRestoreId): void
    {
        foreach (self::unresolvedRecoveryJournals() as $journal) {
            $path = (string) ($journal['journal_path'] ?? '');
            if ($path === '' || !File::isFile($path)) {
                continue;
            }
            unset($journal['journal_path']);
            $journal['status'] = 'resolved_by_manual_recovery';
            $journal['resolved_by'] = $resolvedByRestoreId;
            $journal['resolved_at'] = now()->toIso8601String();
            $encoded = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $tmpPath = $path.'.tmp.'.bin2hex(random_bytes(4));
            File::put($tmpPath, $encoded);
            @chmod($tmpPath, 0600);
            @rename($tmpPath, $path);
            @chmod($path, 0600);
        }
    }

    /**
     * Upload a verified local encrypted backup directory to a separate Laravel disk.
     * manifest.sig is uploaded LAST as the commit marker so partial uploads never pass verify().
     *
     * @param  Closure(string):void|null  $beforeFileUpload
     */
    public function uploadToExternalDisk(
        string $backupDir,
        string $diskName,
        string $remotePrefix,
        ?Closure $beforeFileUpload = null
    ): void {
        $disk = Storage::disk($diskName);
        $baseLen = strlen(rtrim($backupDir, '/\\')) + 1;
        $files = collect(File::allFiles($backupDir))
            ->map(fn ($f) => ['abs' => $f->getPathname(), 'rel' => str_replace('\\', '/', substr($f->getPathname(), $baseLen))])
            ->sortBy(fn ($item) => $item['rel'] === 'manifest.sig' ? 2 : ($item['rel'] === 'manifest.json' ? 1 : 0))
            ->values();

        foreach ($files as $item) {
            if ($beforeFileUpload !== null) {
                $beforeFileUpload($item['rel']);
            }
            $remotePath = trim($remotePrefix, '/').'/'.$item['rel'];
            if (!$disk->put($remotePath, File::get($item['abs']))) {
                throw new RuntimeException("Gagal mengunggah berkas backup '{$item['rel']}' ke disk eksternal '{$diskName}'.");
            }
        }
    }

    /**
     * Download an encrypted backup snapshot from an external Laravel disk into a restricted local dir.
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

        File::ensureDirectoryExists($targetDir, 0700);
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
            File::ensureDirectoryExists(dirname($localPath), 0700);
            File::put($localPath, $contents);
            @chmod($localPath, 0600);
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
     * @return array{0:int,1:int}
     */
    private function restoreDatabaseAtomically(
        string $encDbPath,
        string $encKey,
        ?Closure $beforeTableRestore = null
    ): array {
        $restoredRows = 0;
        $restoredTables = [];

        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use ($encDbPath, $encKey, $beforeTableRestore, &$restoredRows, &$restoredTables): void {
                foreach (array_reverse(self::TABLES) as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->delete();
                    }
                }

                $currentTable = null;
                $batch = [];

                $this->forEachDecryptedDbChunk($encDbPath, $encKey, function (string $chunkPlain) use (
                    $beforeTableRestore,
                    &$currentTable,
                    &$batch,
                    &$restoredRows,
                    &$restoredTables
                ): void {
                    foreach (explode("\n", $chunkPlain) as $line) {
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
                });

                if ($currentTable !== null && $batch !== []) {
                    $this->flushRestoreBatch($currentTable, $batch, $beforeTableRestore, $restoredRows, $restoredTables);
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        return [count($restoredTables), $restoredRows];
    }

    private function compensateFromPreRestoreSnapshot(string $preRestoreDir, ?string $encryptionKey): void
    {
        $manifest = $this->verify($preRestoreDir, $encryptionKey);
        [$encKey] = $this->deriveKeys($encryptionKey);

        $this->restoreDatabaseAtomically($preRestoreDir.DIRECTORY_SEPARATOR.'database.ndjson.enc', $encKey);

        $disk = PrivateStorage::disk();
        $filesDir = $preRestoreDir.DIRECTORY_SEPARATOR.'files';
        $originalPaths = array_keys($manifest['files'] ?? []);
        foreach ($originalPaths as $relativePath) {
            $source = $filesDir.DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $relativePath).'.enc';
            $plaintext = $this->decryptBytes(File::get($source), $encKey, 'file:'.$relativePath);
            if (!$disk->put((string) $relativePath, $plaintext)) {
                throw new RuntimeException('Gagal mengembalikan file pra-restore: '.$relativePath);
            }
        }

        $origLookup = array_flip($originalPaths);
        foreach ($disk->allFiles() as $existingPath) {
            if (PrivateStorage::isInternalMetadataPath($existingPath)) {
                continue;
            }
            if (!isset($origLookup[$existingPath])) {
                $disk->delete($existingPath);
            }
        }

        Workspace::forgetPeriodCache();
        Access::forgetMembershipsCache();
    }

    /**
     * @param  Closure(string):void  $callback
     */
    private function forEachDecryptedDbChunk(string $encDbPath, string $encKey, Closure $callback): void
    {
        $handle = fopen($encDbPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Gagal membuka berkas database terenkripsi.');
        }

        try {
            $chunkIndex = 0;
            while (!feof($handle)) {
                $lenBytes = fread($handle, 4);
                if ($lenBytes === '' || $lenBytes === false) {
                    break;
                }
                if (strlen($lenBytes) !== 4) {
                    throw new RuntimeException('Header frame backup database terpotong.');
                }
                $unpacked = unpack('Nlen', $lenBytes);
                $frameLen = (int) ($unpacked['len'] ?? 0);
                if ($frameLen < 28 || $frameLen > 64 * 1024 * 1024) {
                    throw new RuntimeException('Ukuran frame backup database tidak valid.');
                }
                $encryptedChunk = '';
                while (strlen($encryptedChunk) < $frameLen) {
                    $part = fread($handle, $frameLen - strlen($encryptedChunk));
                    if ($part === '' || $part === false) {
                        throw new RuntimeException('Payload frame backup database terpotong.');
                    }
                    $encryptedChunk .= $part;
                }
                $plainChunk = $this->decryptBytes($encryptedChunk, $encKey, 'database.ndjson:chunk:'.$chunkIndex);
                $callback($plainChunk);
                $chunkIndex++;
            }
        } finally {
            fclose($handle);
        }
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

    private function assertNotPublicPath(string $path): void
    {
        $normalized = str_replace('\\', '/', rtrim($path, '/\\'));
        $publicNorm = str_replace('\\', '/', rtrim(public_path(), '/\\'));
        if ($normalized === $publicNorm || str_starts_with($normalized.'/', $publicNorm.'/')) {
            throw new RuntimeException('Backup dilarang disimpan di dalam direktori public/.');
        }
    }

    private function makeRestrictedTempDir(string $prefix): string
    {
        $dir = storage_path('framework/testing/'.$prefix.'-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($dir, 0700);
        @chmod($dir, 0700);
        return $dir;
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
}
