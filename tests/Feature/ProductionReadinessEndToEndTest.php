<?php

namespace Tests\Feature;

use App\Models\{Announcement, CommitteeMember, Competition, CompetitionRegistration, Division, Document, EventPeriod, ExpenseRequest, FinancialTransaction, InventoryItem, Participant, Prize, Task, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductionReadinessEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Super Admin 2027',
            'email' => 'superadmin-e2e@example.test',
            'password' => 'SuperAman2027!',
            'is_super_admin' => true,
            'is_active' => true,
        ]);
    }

    private function makeRoleUser(EventPeriod $period, string $role, ?string $divisionSlug = null): User
    {
        $divisionId = $divisionSlug
            ? Division::where('event_period_id', $period->id)->where('slug', $divisionSlug)->value('id')
            : null;
        $user = User::create([
            'name' => ucfirst($role).' E2E',
            'email' => uniqid($role.'_', true).'@example.test',
            'password' => 'PanitiaAman2027',
            'is_active' => true,
        ]);
        CommitteeMember::create([
            'event_period_id' => $period->id,
            'user_id' => $user->id,
            'division_id' => $divisionId,
            'role' => $role,
            'is_active' => true,
        ]);
        return $user;
    }

    public function test_scenario_a_and_b_committee_formation_and_task_lifecycle(): void
    {
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $lomba = Division::where('event_period_id', $period->id)->where('slug', 'lomba')->firstOrFail();
        $admin = $this->makeAdmin();

        // Scenario A: Super Admin logs in, creates coordinator & member, member logs in via RT03 ID
        $this->post('/login', ['login_id' => $admin->login_id, 'password' => 'SuperAman2027!'])
            ->assertRedirect(route('dashboard'));

        $this->post(route('people.store'), [
            'name' => 'Koordinator Lomba',
            'email' => 'koor-lomba@example.test',
            'password' => 'Password2027',
            'role' => 'koordinator',
            'division_id' => $lomba->id,
        ])->assertRedirect();

        $this->post(route('people.store'), [
            'name' => 'Anggota Lomba',
            'email' => 'anggota-lomba@example.test',
            'password' => 'Password2027',
            'role' => 'anggota',
            'division_id' => $lomba->id,
        ])->assertRedirect();

        $koordinator = User::where('email', 'koor-lomba@example.test')->firstOrFail();
        $anggota = User::where('email', 'anggota-lomba@example.test')->firstOrFail();

        // Scenario B: Koordinator creates task & assigns PIC, Anggota completes it
        $this->actingAs($koordinator)->post(route('tasks.store'), [
            'title' => 'Siapkan lintasan balap karung',
            'division_id' => $lomba->id,
            'assigned_to' => $anggota->id,
            'priority' => 'high',
        ])->assertRedirect();

        $task = Task::where('title', 'Siapkan lintasan balap karung')->firstOrFail();
        $this->actingAs($anggota)->patch(route('tasks.update', $task), [
            'status' => 'done',
            'note' => 'Lintasan dan karung sudah siap.',
        ])->assertRedirect();

        $this->assertSame('done', $task->fresh()->status);
        $this->assertNotNull($task->fresh()->completed_at);
    }

    public function test_scenario_c_and_d_competition_pii_protection_results_and_prizes(): void
    {
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $koorLomba = $this->makeRoleUser($period, 'koordinator', 'lomba');
        $koorHadiah = $this->makeRoleUser($period, 'koordinator', 'hadiah');

        // Scenario C: Create competition with quota 1, register child participant with guardian PII
        $this->actingAs($koorLomba)->post(route('competitions.store'), [
            'name' => 'Lomba Kelereng Anak',
            'category' => 'Anak',
            'quota' => 1,
            'is_published' => 1,
        ])->assertRedirect();
        $comp = Competition::where('name', 'Lomba Kelereng Anak')->firstOrFail();

        $this->actingAs($koorLomba)->post(route('registrations.store'), [
            'competition_id' => $comp->id,
            'full_name' => 'Raka Pratama',
            'phone' => '081111222333',
            'guardian_name' => 'Ibu Sari',
            'guardian_phone' => '081999888777',
            'age_group' => 'Anak',
        ])->assertRedirect();

        // Quota full prevents second participant
        $this->actingAs($koorLomba)->post(route('registrations.store'), [
            'competition_id' => $comp->id,
            'full_name' => 'Peserta Kedua',
        ])->assertSessionHasErrors('competition_id');

        // Publish result with explicit consent & approved display name
        $participant = Participant::where('full_name', 'Raka Pratama')->firstOrFail();
        $this->actingAs($koorLomba)->post(route('results.store'), [
            'competition_id' => $comp->id,
            'participant_id' => $participant->id,
            'rank_position' => 1,
            'public_display_name' => 'Raka P.',
            'is_published' => 1,
            'public_consent_confirmed' => 1,
        ])->assertRedirect();

        // Public portal shows display name ONLY, never phone or guardian PII
        $this->get('/informasi/hasil')
            ->assertOk()
            ->assertSee('Raka P.')
            ->assertDontSee('081111222333')
            ->assertDontSee('081999888777')
            ->assertDontSee('Ibu Sari');

        // Scenario D: Prize stock & distribution
        $this->actingAs($koorHadiah)->post(route('prizes.store'), [
            'title' => 'Paket Alat Tulis Juara 1',
            'competition_id' => $comp->id,
            'quantity' => 2,
        ])->assertRedirect();
        $prize = Prize::where('title', 'Paket Alat Tulis Juara 1')->firstOrFail();

        $this->actingAs($koorHadiah)->post(route('prizes.distribute', $prize), [
            'recipient_name' => 'Raka P.',
            'quantity' => 1,
        ])->assertRedirect();
        $this->assertSame(1, $prize->fresh()->distributed_quantity);

        $this->actingAs($koorHadiah)->post(route('prizes.distribute', $prize), [
            'recipient_name' => 'Kelebihan',
            'quantity' => 5,
        ])->assertSessionHasErrors('quantity');
    }

    public function test_scenario_e_f_g_h_i_finance_inventory_publication_documents_mentor(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $lomba = Division::where('event_period_id', $period->id)->where('slug', 'lomba')->firstOrFail();

        $ketua = $this->makeRoleUser($period, 'ketua');
        $bendahara = $this->makeRoleUser($period, 'bendahara');
        $sekretaris = $this->makeRoleUser($period, 'sekretaris');
        $anggotaLomba = $this->makeRoleUser($period, 'anggota', 'lomba');
        $perlengkapan = $this->makeRoleUser($period, 'koordinator', 'perlengkapan');
        $publikasi = $this->makeRoleUser($period, 'koordinator', 'publikasi');
        $mentor = $this->makeRoleUser($period, 'mentor');

        // Scenario E: Expense request -> Chair approve -> Bendahara records income & expense with proof
        $this->actingAs($anggotaLomba)->post(route('expenses.store'), [
            'title' => 'Beli tali rafia',
            'division_id' => $lomba->id,
            'amount_requested' => 50000,
        ])->assertRedirect();
        $req = ExpenseRequest::where('title', 'Beli tali rafia')->firstOrFail();

        $this->actingAs($ketua)->patch(route('expenses.review', $req), [
            'status' => 'approved',
            'review_note' => 'Disetujui ketua',
        ])->assertRedirect();
        $this->assertSame('approved', $req->fresh()->status);

        // Concurrent/second review rejected
        $this->actingAs($ketua)->patch(route('expenses.review', $req), [
            'status' => 'rejected',
        ])->assertStatus(422);

        $this->actingAs($bendahara)->post(route('finance.store'), [
            'transaction_type' => 'income',
            'title' => 'Kas Awal RT 03',
            'amount' => 500000,
            'transaction_date' => '2027-07-01',
        ])->assertRedirect();
        $this->actingAs($bendahara)->post(route('finance.store'), [
            'transaction_type' => 'expense',
            'title' => 'Realisasi tali rafia',
            'amount' => 50000,
            'transaction_date' => '2027-07-02',
            'division_id' => $lomba->id,
            'proof' => UploadedFile::fake()->image('struk.jpg', 200, 200),
        ])->assertRedirect();

        $tx = FinancialTransaction::where('title', 'Realisasi tali rafia')->firstOrFail();
        $this->actingAs($bendahara)->get(route('finance.proof', $tx))->assertOk();
        $this->actingAs($anggotaLomba)->get(route('finance.proof', $tx))->assertForbidden();

        // Scenario F: Inventory borrow & return
        $this->actingAs($perlengkapan)->post(route('inventory.store'), [
            'name' => 'Sound System Portable',
            'quantity_total' => 2,
            'condition' => 'baik',
        ])->assertRedirect();
        $inv = InventoryItem::where('name', 'Sound System Portable')->firstOrFail();
        $this->actingAs($perlengkapan)->post(route('inventory.move', $inv), [
            'movement_type' => 'borrow',
            'quantity' => 2,
        ])->assertRedirect();
        $this->assertSame(2, $inv->fresh()->quantity_in_use);
        $this->actingAs($perlengkapan)->post(route('inventory.move', $inv), [
            'movement_type' => 'return',
            'quantity' => 1,
        ])->assertRedirect();
        $this->assertSame(1, $inv->fresh()->quantity_in_use);

        // Scenario G: Publication draft vs published
        $this->actingAs($publikasi)->post(route('announcements.store'), [
            'title' => 'Draf Internal Rahasia',
            'category' => 'umum',
            'status' => 'draft',
            'content' => 'Belum rilis',
        ])->assertRedirect();
        $this->actingAs($publikasi)->post(route('announcements.store'), [
            'title' => 'Kerja Bakti 10 Agustus',
            'category' => 'penting',
            'status' => 'published',
            'content' => 'Hadir pukul 07.00 WIB.',
        ])->assertRedirect();
        $this->get('/informasi/pengumuman')
            ->assertOk()
            ->assertSee('Kerja Bakti 10 Agustus')
            ->assertDontSee('Draf Internal Rahasia');

        // Scenario H: Secretary private document download ACL
        $this->actingAs($sekretaris)->post(route('documents.store'), [
            'title' => 'Proposal Lomba 2027',
            'document_type' => 'proposal',
            'division_id' => $lomba->id,
            'file' => UploadedFile::fake()->create('proposal.pdf', 120, 'application/pdf'),
        ])->assertRedirect();
        $doc = Document::where('title', 'Proposal Lomba 2027')->firstOrFail();
        $this->actingAs($anggotaLomba)->get(route('documents.download', $doc))->assertOk();
        $this->actingAs($perlengkapan)->get(route('documents.download', $doc))->assertForbidden();

        // Scenario I: Mentor writes feedback, blocked from finance/operational mutations
        $this->actingAs($mentor)->post(route('mentor.store'), [
            'division_id' => $lomba->id,
            'feedback_text' => 'Pastikan jadwal anak tidak bentrok dengan istirahat siang.',
        ])->assertRedirect();
        $this->actingAs($mentor)->post(route('finance.store'), [
            'transaction_type' => 'expense',
            'title' => 'Mentor Coba Input',
            'amount' => 1000,
            'transaction_date' => '2027-07-02',
        ])->assertForbidden();
    }

    public function test_scenario_j_and_k_period_rollover_deactivation_and_failure_modes(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period2027 = EventPeriod::where('status', 'active')->firstOrFail();
        $admin = $this->makeAdmin();
        $ketua2027 = $this->makeRoleUser($period2027, 'ketua');

        // Scenario J: Period rollover 2027 -> 2028 isolates old roles & preserves archive
        $this->actingAs($admin)->post(route('periods.store'), [
            'year' => 2028,
            'name' => 'Semarak Kemerdekaan RT 03 2028',
        ])->assertRedirect();
        $period2028 = EventPeriod::where('year', 2028)->firstOrFail();

        $this->actingAs($admin)->patch(route('periods.activate', $period2028))->assertRedirect();
        $this->assertSame('archived', $period2027->fresh()->status);
        $this->assertSame('active', $period2028->fresh()->status);
        $this->actingAs($ketua2027)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($admin)->get(route('archive.index'))->assertOk()->assertSee('2027');

        // Scenario K1: Deactivated user is immediately logged out & redirected to login
        $staff = $this->makeRoleUser($period2028, 'sekretaris');
        $this->actingAs($staff)->get(route('dashboard'))->assertOk();
        $staff->update(['is_active' => false]);
        $this->actingAs($staff)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Scenario K2: Oversized file upload rejected without orphan file
        $this->actingAs($admin)->post(route('documents.store'), [
            'title' => 'File Terlalu Besar',
            'document_type' => 'laporan',
            'file' => UploadedFile::fake()->create('huge.pdf', 12000, 'application/pdf'),
        ])->assertSessionHasErrors('file');
        $this->assertSame([], Storage::disk('local')->allFiles('private/documents'));

        // Scenario K3: Missing file on disk returns clean 404, not 500
        $missingDoc = Document::create([
            'event_period_id' => $period2028->id,
            'uploaded_by' => $admin->id,
            'title' => 'Dokumen Hilang',
            'document_type' => 'surat',
            'file_path' => 'private/documents/'.$period2028->id.'/tidak-ada.pdf',
            'original_name' => 'tidak-ada.pdf',
        ]);
        $this->actingAs($admin)->get(route('documents.download', $missingDoc))->assertNotFound();

        // Scenario K4: old() input preserved on validation error
        $this->actingAs($admin)->from(route('announcements.index'))
            ->post(route('announcements.store'), [
                'title' => 'Judul Tetap Tersimpan',
                'category' => 'umum',
                'status' => 'invalid_status',
                'content' => 'Isi tetap ada',
            ])->assertRedirect(route('announcements.index'))
            ->assertSessionHasErrors('status');

        $this->actingAs($admin)->get(route('announcements.index'))
            ->assertOk()
            ->assertSee('Judul Tetap Tersimpan')
            ->assertSee('Isi tetap ada');
    }
}
