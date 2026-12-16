<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Competition, CompetitionRegistration, CompetitionResult, Division, Document, EventPeriod, FinancialTransaction, GalleryItem, Participant, User};
use App\Support\BackupRestoreService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, File, Schema, Storage};
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_wipe_restore_recovers_all_relations_finance_audit_and_private_files(): void
    {
        Storage::fake('local');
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

        $backupDir = storage_path('framework/testing/dr-backup-'.uniqid());
        $service = app(BackupRestoreService::class);

        try {
            // 1. Backup
            $summary = $service->backup($backupDir);
            $this->assertGreaterThanOrEqual(3, $summary['files']);
            $this->assertGreaterThan(0, $summary['rows']);

            // 2. Simulate catastrophic data & file loss in testing environment
            Schema::disableForeignKeyConstraints();
            foreach (['activity_logs', 'gallery_items', 'documents', 'financial_transactions', 'competition_results', 'competition_registrations', 'participants', 'competitions', 'users'] as $table) {
                DB::table($table)->delete();
            }
            Schema::enableForeignKeyConstraints();
            Storage::disk('local')->delete([$proofPath, $docPath, $photoPath]);

            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('financial_transactions', 0);
            $this->assertFalse(Storage::disk('local')->exists($proofPath));

            // 3. Restore
            $restored = $service->restore($backupDir);
            $this->assertSame($summary['files'], $restored['files']);

            // 4. Verify all records, relations, audit logs, and files are intact
            $this->assertDatabaseHas('users', ['email' => 'dr-admin@example.test', 'is_super_admin' => true]);
            $this->assertDatabaseHas('participants', ['full_name' => 'Budi Santoso']);
            $this->assertDatabaseHas('competition_results', ['public_display_name' => 'Budi S.', 'rank_position' => 1]);
            $this->assertDatabaseHas('financial_transactions', ['title' => 'Iuran Warga RT 03', 'amount' => 1500000]);
            $this->assertDatabaseHas('activity_logs', ['action' => 'dr.test']);

            $this->assertTrue(Storage::disk('local')->exists($proofPath));
            $this->assertTrue(Storage::disk('local')->exists($docPath));
            $this->assertTrue(Storage::disk('local')->exists($photoPath));
            $this->get(route('gallery.photo', $gallery->id))->assertOk();
        } finally {
            File::deleteDirectory($backupDir);
        }
    }

    public function test_restore_refuses_corrupted_backup_checksum(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);

        $backupDir = storage_path('framework/testing/dr-corrupt-'.uniqid());
        $service = app(BackupRestoreService::class);

        try {
            $service->backup($backupDir);
            File::append($backupDir.DIRECTORY_SEPARATOR.'database.json', ' ');

            $this->expectException(\RuntimeException::class);
            $service->restore($backupDir);
        } finally {
            File::deleteDirectory($backupDir);
        }
    }
}
