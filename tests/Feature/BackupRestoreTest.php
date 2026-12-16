<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Competition, CompetitionRegistration, CompetitionResult, Division, Document, EventPeriod, FinancialTransaction, GalleryItem, Participant, User};
use App\Support\{BackupRestoreService, RestoreException};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, File, Schema, Storage};
use RuntimeException;
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    private string $testKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testKey = 'base64:'.base64_encode(str_repeat('K', 32));
        config(['filesystems.backup_encryption_key' => $this->testKey]);
    }

    public function test_encrypted_backup_external_reverify_and_restore_recovers_all_relations_and_files(): void
    {
        Storage::fake('local');
        Storage::fake('external_backup');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $division = Division::where('event_period_id', $period->id)->where('slug', 'lomba')->firstOrFail();

        $admin = User::create([
            'name' => 'Super Admin DR',
            'email' => 'dr-admin@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $competition = Competition::create([
            'event_period_id' => $period->id,
            'name' => 'Balap Karung DR',
            'category' => 'Anak',
            'quota' => 10,
            'is_published' => true,
        ]);
        $participant = Participant::create([
            'event_period_id' => $period->id,
            'created_by' => $admin->id,
            'full_name' => 'Budi Santoso',
            'guardian_name' => 'Pak Santoso',
            'guardian_phone' => '081234567890',
        ]);
        CompetitionRegistration::create([
            'competition_id' => $competition->id,
            'participant_id' => $participant->id,
            'registered_by' => $admin->id,
            'registration_code' => 'RT03-DR-001',
            'status' => 'confirmed',
        ]);
        CompetitionResult::create([
            'competition_id' => $competition->id,
            'participant_id' => $participant->id,
            'created_by' => $admin->id,
            'rank_position' => 1,
            'public_display_name' => 'Budi S.',
            'is_published' => true,
        ]);

        $proofPath = 'private/finance/'.$period->id.'/kwitansi.pdf';
        Storage::disk('local')->put($proofPath, '%PDF-1.4 kwitansi-v1');
        FinancialTransaction::create([
            'event_period_id' => $period->id,
            'division_id' => $division->id,
            'created_by' => $admin->id,
            'transaction_type' => 'income',
            'title' => 'Iuran Warga RT 03',
            'amount' => 1500000,
            'transaction_date' => '2027-07-01',
            'proof_file' => $proofPath,
            'proof_name' => 'kwitansi.pdf',
        ]);

        $docPath = 'private/documents/'.$period->id.'/surat-izin.pdf';
        Storage::disk('local')->put($docPath, '%PDF-1.4 surat-izin-v1');
        Document::create([
            'event_period_id' => $period->id,
            'division_id' => $division->id,
            'uploaded_by' => $admin->id,
            'title' => 'Surat Izin Lingkungan',
            'document_type' => 'surat',
            'file_path' => $docPath,
            'original_name' => 'surat-izin.pdf',
        ]);

        $photoPath = 'private/gallery/'.$period->id.'/foto.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Storage::disk('local')->put($photoPath, $png);
        $gallery = GalleryItem::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Kerja Bakti RT 03',
            'file_path' => $photoPath,
            'mime_type' => 'image/png',
            'consent_confirmed' => true,
            'is_published' => true,
        ]);

        ActivityLog::create([
            'event_period_id' => $period->id,
            'user_id' => $admin->id,
            'action' => 'dr.test',
            'description' => 'Audit log sebelum bencana simulasi',
        ]);

        $snapshotName = 'rt03-dr-'.uniqid();
        $backupDir = storage_path('framework/testing/'.$snapshotName);
        $downloadDir = storage_path('framework/testing/ext-'.$snapshotName);
        $service = app(BackupRestoreService::class);
        $restoredResult = null;

        try {
            // 1. Encrypted backup + external upload + automatic re-download verification
            $summary = $service->backup($backupDir, $this->testKey, 'external_backup');
            $this->assertSame(3, $summary['files']);
            $this->assertTrue($summary['external_verified']);

            // Zero plaintext DB files and zero plaintext PII on disk
            $this->assertFalse(File::isFile($backupDir.DIRECTORY_SEPARATOR.'database.ndjson'));
            $rawEnc = File::get($backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc');
            $this->assertStringNotContainsString('Budi Santoso', $rawEnc);
            $this->assertStringNotContainsString('081234567890', $rawEnc);
            $this->assertStringNotContainsString('Iuran Warga RT 03', $rawEnc);

            // 2. Modify existing file + add extra file + wipe DB to simulate drift/loss
            Storage::disk('local')->put($docPath, '%PDF-1.4 surat-izin-MODIFIED');
            Storage::disk('local')->put('private/documents/'.$period->id.'/obsolete.pdf', 'obsolete');
            Schema::disableForeignKeyConstraints();
            foreach (['activity_logs', 'gallery_items', 'documents', 'financial_transactions', 'competition_results', 'competition_registrations', 'participants', 'competitions', 'users'] as $table) {
                DB::table($table)->delete();
            }
            Schema::enableForeignKeyConstraints();
            Storage::disk('local')->delete([$proofPath, $photoPath]);

            // 3. Download from external disk and restore
            $service->downloadFromExternalDisk('external_backup', $snapshotName, $downloadDir);
            $restoredResult = $service->restore($downloadDir, $this->testKey);
            $this->assertSame(3, $restoredResult['files']);
            $this->assertFileExists($restoredResult['journal_path']);

            // 4. Verify records, IDs, relations, restored file content, and removal of obsolete file
            $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'dr-admin@example.test', 'is_super_admin' => true]);
            $this->assertDatabaseHas('participants', ['id' => $participant->id, 'full_name' => 'Budi Santoso']);
            $this->assertDatabaseHas('competition_results', ['public_display_name' => 'Budi S.', 'rank_position' => 1]);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Iuran Warga RT 03', 'amount' => 1500000]);
            $this->assertDatabaseHas('activity_logs', ['action' => 'dr.test']);

            $this->assertSame('%PDF-1.4 surat-izin-v1', Storage::disk('local')->get($docPath));
            $this->assertFalse(Storage::disk('local')->exists('private/documents/'.$period->id.'/obsolete.pdf'));
            $this->get(route('gallery.photo', $gallery->id))->assertOk();
        } finally {
            File::deleteDirectory($backupDir);
            File::deleteDirectory($downloadDir);
            if ($restoredResult) {
                File::deleteDirectory($restoredResult['pre_restore_snapshot']);
                File::delete($restoredResult['journal_path']);
            }
        }
    }

    public function test_mid_db_restore_failure_rolls_back_atomically_and_preserves_live_data(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $admin = User::create([
            'name' => 'Admin Snapshot',
            'email' => 'admin-snap@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);
        FinancialTransaction::create([
            'event_period_id' => $period->id,
            'created_by' => $admin->id,
            'transaction_type' => 'income',
            'title' => 'Transaksi Snapshot Lama',
            'amount' => 100000,
            'transaction_date' => '2027-07-01',
        ]);

        $backupDir = storage_path('framework/testing/dr-db-fail-'.uniqid());
        $service = app(BackupRestoreService::class);
        $caught = null;

        try {
            $service->backup($backupDir, $this->testKey);

            $liveUser = User::create([
                'name' => 'Panitia Live Baru',
                'email' => 'live-new@example.test',
                'password' => 'PasswordAman123',
                'is_active' => true,
            ]);
            FinancialTransaction::create([
                'event_period_id' => $period->id,
                'created_by' => $liveUser->id,
                'transaction_type' => 'income',
                'title' => 'Transaksi Live Harus Selamat',
                'amount' => 250000,
                'transaction_date' => '2027-07-05',
            ]);

            try {
                $service->restore($backupDir, $this->testKey, function (string $table): void {
                    if ($table === 'financial_transactions') {
                        throw new RuntimeException('Simulated mid-restore DB failure');
                    }
                });
                $this->fail('Expected simulated DB restore failure');
            } catch (RestoreException $e) {
                $caught = $e;
                $this->assertSame(RestoreException::STATE_DB_ROLLED_BACK, $e->recoveryState);
            }

            $this->assertDatabaseHas('users', ['email' => 'live-new@example.test']);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Transaksi Live Harus Selamat', 'amount' => 250000]);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Transaksi Snapshot Lama', 'amount' => 100000]);
        } finally {
            File::deleteDirectory($backupDir);
            if ($caught?->preRestoreSnapshotPath) {
                File::deleteDirectory($caught->preRestoreSnapshotPath);
            }
            if ($caught?->journalPath) {
                File::delete($caught->journalPath);
            }
        }
    }

    public function test_post_db_commit_file_failure_triggers_compensating_rollback_of_both_db_and_files(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $admin = User::create([
            'name' => 'Admin PostCommit',
            'email' => 'postcommit-admin@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $doc1 = 'private/documents/'.$period->id.'/a-doc1.pdf';
        $doc2 = 'private/documents/'.$period->id.'/b-doc2.pdf';
        Storage::disk('local')->put($doc1, 'DOC1-SNAPSHOT-V1');
        Storage::disk('local')->put($doc2, 'DOC2-SNAPSHOT-V1');

        Document::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Dokumen 1',
            'document_type' => 'surat',
            'file_path' => $doc1,
            'original_name' => 'a-doc1.pdf',
        ]);
        Document::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Dokumen 2',
            'document_type' => 'surat',
            'file_path' => $doc2,
            'original_name' => 'b-doc2.pdf',
        ]);

        $backupDir = storage_path('framework/testing/dr-file-fail-'.uniqid());
        $service = app(BackupRestoreService::class);
        $caught = null;

        try {
            $service->backup($backupDir, $this->testKey);

            // Mutate live DB and files AFTER backup snapshot was taken.
            Storage::disk('local')->put($doc1, 'DOC1-LIVE-V2');
            Storage::disk('local')->put($doc2, 'DOC2-LIVE-V2');
            $doc3 = 'private/documents/'.$period->id.'/c-live-only.pdf';
            Storage::disk('local')->put($doc3, 'DOC3-LIVE-ONLY');
            Document::create([
                'event_period_id' => $period->id,
                'uploaded_by' => $admin->id,
                'title' => 'Dokumen Live Baru',
                'document_type' => 'laporan',
                'file_path' => $doc3,
                'original_name' => 'c-live-only.pdf',
            ]);

            // Inject storage failure AFTER DB commit and AFTER doc1 was overwritten, right before doc2!
            try {
                $service->restore(
                    $backupDir,
                    $this->testKey,
                    null,
                    function (string $relativePath) use ($doc2): void {
                        if ($relativePath === $doc2) {
                            throw new RuntimeException('Simulated storage disconnect / disk full after DB commit');
                        }
                    }
                );
                $this->fail('Expected simulated post-DB-commit file failure');
            } catch (RestoreException $e) {
                $caught = $e;
                $this->assertSame(RestoreException::STATE_COMPENSATED_ROLLED_BACK, $e->recoveryState);
                $journal = json_decode(File::get((string) $e->journalPath), true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame('compensated_rolled_back', $journal['status']);
            }

            // BOTH DB and files must be restored to live pre-restore state (no half-restored drift!).
            $this->assertDatabaseHas('documents', ['title' => 'Dokumen Live Baru']);
            $this->assertSame('DOC1-LIVE-V2', Storage::disk('local')->get($doc1));
            $this->assertSame('DOC2-LIVE-V2', Storage::disk('local')->get($doc2));
            $this->assertSame('DOC3-LIVE-ONLY', Storage::disk('local')->get($doc3));
        } finally {
            File::deleteDirectory($backupDir);
            if ($caught?->preRestoreSnapshotPath) {
                File::deleteDirectory($caught->preRestoreSnapshotPath);
            }
            if ($caught?->journalPath) {
                File::delete($caught->journalPath);
            }
        }
    }

    public function test_backup_handles_concurrent_upload_and_fails_closed_on_deleted_file_or_partial_external_upload(): void
    {
        Storage::fake('local');
        Storage::fake('external_backup');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $admin = User::create([
            'name' => 'Admin Consistency',
            'email' => 'consistency@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $docPath = 'private/documents/'.$period->id.'/konsisten.pdf';
        Storage::disk('local')->put($docPath, '%PDF-1.4 konsisten');
        Document::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Dokumen Konsisten',
            'document_type' => 'surat',
            'file_path' => $docPath,
            'original_name' => 'konsisten.pdf',
        ]);

        $service = app(BackupRestoreService::class);
        $dir1 = storage_path('framework/testing/dr-concurrent-upload-'.uniqid());
        $dir2 = storage_path('framework/testing/dr-concurrent-delete-'.uniqid());
        $dir3 = storage_path('framework/testing/dr-partial-ext-'.uniqid());
        $dl3 = storage_path('framework/testing/dr-partial-ext-dl-'.uniqid());

        try {
            // 1. Concurrent upload during backup does not break snapshot consistency
            $res = $service->backup($dir1, $this->testKey, null, function () use ($period): void {
                Storage::disk('local')->put('private/documents/'.$period->id.'/late-upload.pdf', 'uploaded-mid-backup');
            });
            $this->assertSame(1, $res['files']);

            // 2. Referenced file deleted during backup must fail closed
            try {
                $service->backup($dir2, $this->testKey, null, function (string $path): void {
                    Storage::disk('local')->delete($path);
                });
                $this->fail('Expected consistency error when referenced file is deleted mid-backup');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Inkonsistensi backup', $e->getMessage());
            }

            // Restore the file for test 3
            Storage::disk('local')->put($docPath, '%PDF-1.4 konsisten');

            // 3. Partial external upload (e.g. external disk full before manifest.sig) fails & remote snapshot cannot pass verify
            try {
                $service->backup($dir3, $this->testKey, 'external_backup', null, function (string $rel): void {
                    if ($rel === 'manifest.sig') {
                        throw new RuntimeException('Simulated external disk full');
                    }
                });
                $this->fail('Expected external upload failure');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('disk full', $e->getMessage());
            }

            $service->downloadFromExternalDisk('external_backup', basename($dir3), $dl3);
            $this->expectException(RuntimeException::class);
            $service->verify($dl3, $this->testKey);
        } finally {
            File::deleteDirectory($dir1);
            File::deleteDirectory($dir2);
            File::deleteDirectory($dir3);
            File::deleteDirectory($dl3);
        }
    }

    public function test_tampered_manifest_ciphertext_or_wrong_key_is_rejected_before_restore(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);

        $backupDir = storage_path('framework/testing/dr-tamper-'.uniqid());
        $service = app(BackupRestoreService::class);

        try {
            $service->backup($backupDir, $this->testKey);

            $wrongKey = 'base64:'.base64_encode(str_repeat('Z', 32));
            try {
                $service->verify($backupDir, $wrongKey);
                $this->fail('Expected wrong key rejection');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('HMAC', $e->getMessage());
            }

            $origManifest = File::get($backupDir.DIRECTORY_SEPARATOR.'manifest.json');
            File::put($backupDir.DIRECTORY_SEPARATOR.'manifest.json', $origManifest.' ');
            try {
                $service->verify($backupDir, $this->testKey);
                $this->fail('Expected tampered manifest rejection');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('HMAC', $e->getMessage());
            }
            File::put($backupDir.DIRECTORY_SEPARATOR.'manifest.json', $origManifest);

            File::append($backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc', 'X');
            $this->expectException(RuntimeException::class);
            $service->restore($backupDir, $this->testKey);
        } finally {
            File::deleteDirectory($backupDir);
        }
    }

    public function test_interrupted_restore_after_db_commit_survives_restart_blocks_writes_and_recovers_manually(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $admin = User::create([
            'name' => 'Admin Crash Recovery',
            'email' => 'crash-admin@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $docPath = 'private/documents/'.$period->id.'/crash-doc.pdf';
        Storage::disk('local')->put($docPath, 'CRASH-DOC-PRE-RESTORE');
        Document::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Dokumen Sebelum Crash',
            'document_type' => 'surat',
            'file_path' => $docPath,
            'original_name' => 'crash-doc.pdf',
        ]);

        // Simulate persistent Railway Volume mounted outside container /app.
        $persistentRoot = dirname(base_path()).DIRECTORY_SEPARATOR.'rt03-sim-vol-'.uniqid();
        File::ensureDirectoryExists($persistentRoot, 0700);
        config(['filesystems.private_storage_root' => $persistentRoot]);

        $service = app(BackupRestoreService::class);
        $preSnapshotDir = $persistentRoot.DIRECTORY_SEPARATOR.'.rt03-recovery'.DIRECTORY_SEPARATOR.'pre-restore-snapshots'.DIRECTORY_SEPARATOR.'rt03-pre-crash-001';
        $journalDir = $persistentRoot.DIRECTORY_SEPARATOR.'.rt03-recovery'.DIRECTORY_SEPARATOR.'journals';
        $journalFile = $journalDir.DIRECTORY_SEPARATOR.'restore-crash-001.json';
        $manualResult = null;

        try {
            // 1. Pre-restore snapshot captured on persistent volume before crash.
            $service->backup($preSnapshotDir, $this->testKey);

            // 2. Simulate hard process kill AFTER DB commit & partial file overwrite:
            //    DB and file drifted, and persistent journal was left in 'files_promoting'.
            Document::where('title', 'Dokumen Sebelum Crash')->delete();
            Storage::disk('local')->put($docPath, 'CORRUPT-PARTIAL-FILE');
            File::ensureDirectoryExists($journalDir, 0700);
            File::put($journalFile, json_encode([
                'restore_id' => 'restore-crash-001',
                'pre_restore_snapshot' => $preSnapshotDir,
                'status' => 'files_promoting',
                'updated_at' => now()->toIso8601String(),
            ], JSON_PRETTY_PRINT));

            // 3. Simulate container restart: in-memory cache/locks cleared, but persistent
            //    volume journal still exists -> application MUST detect unresolved recovery
            //    and block all write requests with 503.
            \Illuminate\Support\Facades\Cache::flush();
            $this->assertTrue(BackupRestoreService::hasUnresolvedRecovery());
            $this->actingAs($admin)
                ->post(route('announcements.store'), [
                    'title' => 'Diblokir Saat Recovery',
                    'category' => 'umum',
                    'status' => 'draft',
                    'content' => 'Tidak boleh tersimpan',
                ])
                ->assertStatus(503);
            $this->assertDatabaseMissing('announcements', ['title' => 'Diblokir Saat Recovery']);

            // 4. Operator runs manual recovery from persisted pre-restore snapshot.
            $manualResult = $service->restore($preSnapshotDir, $this->testKey);

            // 5. Verify DB, file, and prior interrupted journal are all cleanly recovered,
            //    and normal writes are unblocked again.
            $this->assertFalse(BackupRestoreService::hasUnresolvedRecovery());
            $resolvedJournal = json_decode(File::get($journalFile), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('resolved_by_manual_recovery', $resolvedJournal['status']);
            $this->assertDatabaseHas('documents', ['title' => 'Dokumen Sebelum Crash']);
            $this->assertSame('CRASH-DOC-PRE-RESTORE', Storage::disk('local')->get($docPath));

            $this->actingAs($admin)
                ->post(route('announcements.store'), [
                    'title' => 'Boleh Setelah Recovery',
                    'category' => 'umum',
                    'status' => 'draft',
                    'content' => 'Normal kembali',
                ])
                ->assertRedirect();
            $this->assertDatabaseHas('announcements', ['title' => 'Boleh Setelah Recovery']);
        } finally {
            config(['filesystems.private_storage_root' => '']);
            File::deleteDirectory($persistentRoot);
            if ($manualResult && File::isDirectory($manualResult['pre_restore_snapshot'])) {
                File::deleteDirectory($manualResult['pre_restore_snapshot']);
            }
        }
    }

    public function test_crash_in_db_committing_window_and_corrupt_journal_both_fail_closed_and_recover_manually(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $admin = User::create([
            'name' => 'Admin Crash Window',
            'email' => 'window-admin@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $docPath = 'private/documents/'.$period->id.'/window-doc.pdf';
        Storage::disk('local')->put($docPath, 'WINDOW-DOC-ORIGINAL');
        Document::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Dokumen Window Asli',
            'document_type' => 'surat',
            'file_path' => $docPath,
            'original_name' => 'window-doc.pdf',
        ]);

        $persistentRecovery = dirname(base_path()).DIRECTORY_SEPARATOR.'rt03-sim-rec-'.uniqid();
        File::ensureDirectoryExists($persistentRecovery, 0700);
        config(['filesystems.recovery_storage_root' => $persistentRecovery]);

        $service = app(BackupRestoreService::class);
        $preSnapshotDir = $persistentRecovery.DIRECTORY_SEPARATOR.'pre-restore-snapshots'.DIRECTORY_SEPARATOR.'rt03-pre-window';
        $journalDir = $persistentRecovery.DIRECTORY_SEPARATOR.'journals';
        $committingJournal = $journalDir.DIRECTORY_SEPARATOR.'restore-window-committing.json';
        $corruptJournal = $journalDir.DIRECTORY_SEPARATOR.'restore-window-corrupt.json';
        $manualResult = null;

        try {
            $service->backup($preSnapshotDir, $this->testKey);

            // Case 1: Crash right after DB commit BEFORE journal transitioned from db_committing -> db_committed.
            Document::where('title', 'Dokumen Window Asli')->delete();
            File::ensureDirectoryExists($journalDir, 0700);
            File::put($committingJournal, json_encode([
                'restore_id' => 'restore-window-committing',
                'pre_restore_snapshot' => $preSnapshotDir,
                'status' => 'db_committing',
                'updated_at' => now()->toIso8601String(),
            ], JSON_PRETTY_PRINT));

            // Simulate restart (cache lock cleared) -> MUST fail closed and block writes with 503.
            \Illuminate\Support\Facades\Cache::flush();
            $this->assertTrue(BackupRestoreService::hasUnresolvedRecovery());
            $this->actingAs($admin)->post(route('announcements.store'), [
                'title' => 'Harus Diblokir Saat db_committing',
                'category' => 'umum',
                'status' => 'draft',
                'content' => 'Blocked',
            ])->assertStatus(503);

            // Case 2: Torn/corrupt journal mid-write -> MUST ALSO fail closed.
            File::put($corruptJournal, '{"restore_id":"restore-window-corrupt","status":"db_com');
            $unresolved = BackupRestoreService::unresolvedRecoveryJournals();
            $statuses = array_column($unresolved, 'status');
            $this->assertContains('db_committing', $statuses);
            $this->assertContains('corrupt_journal_unknown_state', $statuses);

            // Manual recovery from persisted pre-restore snapshot resolves BOTH journals and restores DB + files.
            $manualResult = $service->restore($preSnapshotDir, $this->testKey);
            $this->assertFalse(BackupRestoreService::hasUnresolvedRecovery());
            $this->assertDatabaseHas('documents', ['title' => 'Dokumen Window Asli']);
            $this->assertSame('WINDOW-DOC-ORIGINAL', Storage::disk('local')->get($docPath));

            // Writes work normally again after verified recovery.
            $this->actingAs($admin)->post(route('announcements.store'), [
                'title' => 'Aman Setelah Manual Recovery',
                'category' => 'umum',
                'status' => 'draft',
                'content' => 'Allowed',
            ])->assertRedirect();
        } finally {
            config(['filesystems.recovery_storage_root' => '']);
            File::deleteDirectory($persistentRecovery);
            if ($manualResult && File::isDirectory($manualResult['pre_restore_snapshot'])) {
                File::deleteDirectory($manualResult['pre_restore_snapshot']);
            }
        }
    }

    public function test_backup_refuses_public_directory_and_missing_encryption_key(): void
    {
        $service = app(BackupRestoreService::class);

        try {
            $service->backup(public_path('backups/illegal'), $this->testKey);
            $this->fail('Expected public path rejection');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('public/', $e->getMessage());
        }

        config(['filesystems.backup_encryption_key' => '']);
        $this->expectException(RuntimeException::class);
        $service->backup(storage_path('framework/testing/no-key-'.uniqid()));
    }
}
