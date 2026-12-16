<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Competition, CompetitionRegistration, CompetitionResult, Division, Document, EventPeriod, FinancialTransaction, GalleryItem, Participant, User};
use App\Support\BackupRestoreService;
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

    public function test_encrypted_backup_wipe_atomic_restore_recovers_all_relations_and_files(): void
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
        Storage::disk('local')->put($proofPath, '%PDF-1.4 kwitansi-dr');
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
        Storage::disk('local')->put($docPath, '%PDF-1.4 surat-izin-dr');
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

        try {
            // 1. Encrypted backup + upload to external disk
            $summary = $service->backup($backupDir, $this->testKey, 'external_backup');
            $this->assertGreaterThanOrEqual(3, $summary['files']);
            $this->assertSame('external_backup', $summary['external_disk']);

            // Verify PII and finance data are encrypted on disk (not plaintext)
            $rawEnc = File::get($backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc');
            $this->assertStringNotContainsString('Budi Santoso', $rawEnc);
            $this->assertStringNotContainsString('081234567890', $rawEnc);
            $this->assertStringNotContainsString('Iuran Warga RT 03', $rawEnc);

            // 2. Simulate total loss in isolated test DB & local private disk
            Schema::disableForeignKeyConstraints();
            foreach (['activity_logs', 'gallery_items', 'documents', 'financial_transactions', 'competition_results', 'competition_registrations', 'participants', 'competitions', 'users'] as $table) {
                DB::table($table)->delete();
            }
            Schema::enableForeignKeyConstraints();
            Storage::disk('local')->delete([$proofPath, $docPath, $photoPath]);

            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('financial_transactions', 0);
            $this->assertFalse(Storage::disk('local')->exists($proofPath));

            // 3. Download from external backup disk and restore atomically
            $service->downloadFromExternalDisk('external_backup', $snapshotName, $downloadDir);
            $restored = $service->restore($downloadDir, $this->testKey);
            $this->assertSame($summary['files'], $restored['files']);

            // 4. Verify all records, IDs, relations, audit logs, and files are intact
            $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'dr-admin@example.test', 'is_super_admin' => true]);
            $this->assertDatabaseHas('participants', ['id' => $participant->id, 'full_name' => 'Budi Santoso']);
            $this->assertDatabaseHas('competition_results', ['public_display_name' => 'Budi S.', 'rank_position' => 1]);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Iuran Warga RT 03', 'amount' => 1500000]);
            $this->assertDatabaseHas('activity_logs', ['action' => 'dr.test']);

            $this->assertTrue(Storage::disk('local')->exists($proofPath));
            $this->assertTrue(Storage::disk('local')->exists($docPath));
            $this->assertTrue(Storage::disk('local')->exists($photoPath));
            $this->get(route('gallery.photo', $gallery->id))->assertOk();
        } finally {
            File::deleteDirectory($backupDir);
            File::deleteDirectory($downloadDir);
        }
    }

    public function test_mid_restore_failure_rolls_back_atomically_and_preserves_existing_data(): void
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

        $backupDir = storage_path('framework/testing/dr-rollback-'.uniqid());
        $service = app(BackupRestoreService::class);

        try {
            $service->backup($backupDir, $this->testKey);

            // Add newer live data after backup was taken.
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

            // Inject a deliberate failure right before restoring financial_transactions.
            try {
                $service->restore($backupDir, $this->testKey, function (string $table): void {
                    if ($table === 'financial_transactions') {
                        throw new RuntimeException('Simulated mid-restore DB failure');
                    }
                });
                $this->fail('Expected simulated restore failure');
            } catch (RuntimeException $e) {
                $this->assertSame('Simulated mid-restore DB failure', $e->getMessage());
            }

            // Entire transaction must have rolled back: live data is 100% untouched!
            $this->assertDatabaseHas('users', ['email' => 'live-new@example.test']);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Transaksi Live Harus Selamat', 'amount' => 250000]);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Transaksi Snapshot Lama', 'amount' => 100000]);
        } finally {
            File::deleteDirectory($backupDir);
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

            // 1. Wrong key fails HMAC authentication
            $wrongKey = 'base64:'.base64_encode(str_repeat('Z', 32));
            try {
                $service->verify($backupDir, $wrongKey);
                $this->fail('Expected wrong key rejection');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('HMAC', $e->getMessage());
            }

            // 2. Tampered manifest fails HMAC
            $origManifest = File::get($backupDir.DIRECTORY_SEPARATOR.'manifest.json');
            File::put($backupDir.DIRECTORY_SEPARATOR.'manifest.json', $origManifest.' ');
            try {
                $service->verify($backupDir, $this->testKey);
                $this->fail('Expected tampered manifest rejection');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('HMAC', $e->getMessage());
            }
            File::put($backupDir.DIRECTORY_SEPARATOR.'manifest.json', $origManifest);

            // 3. Tampered ciphertext fails integrity/GCM
            File::append($backupDir.DIRECTORY_SEPARATOR.'database.ndjson.enc', 'X');
            $this->expectException(RuntimeException::class);
            $service->restore($backupDir, $this->testKey);
        } finally {
            File::deleteDirectory($backupDir);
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
