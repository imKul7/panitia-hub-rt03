<?php

namespace Tests\Feature;

use App\Models\{
    CommitteeMember,
    Division,
    Document,
    EventPeriod,
    ExpenseRequest,
    FinancialTransaction,
    InventoryItem,
    MentorFeedback,
    Prize,
    Task,
    User,
};
use App\Support\PrivateStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConcurrencyAndFinanceHardeningTest extends TestCase
{
    use RefreshDatabase;

    private EventPeriod $period;
    private Division $divLomba;
    private User $ketua;
    private User $wakil;
    private User $bendahara;
    private User $sekretaris;
    private User $koord;
    private User $mentor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PrivateStorage::diskName());

        $this->period = EventPeriod::create([
            'year' => 2027,
            'name' => 'Semarak Kemerdekaan RT 03 2027',
            'tagline' => 'Uji Hardening',
            'event_date' => '2027-08-17',
            'status' => 'active',
        ]);
        $this->divLomba = Division::create([
            'event_period_id' => $this->period->id,
            'slug' => 'lomba',
            'name' => 'Lomba',
            'description' => 'Divisi lomba',
        ]);
        $divHadiah = Division::create([
            'event_period_id' => $this->period->id,
            'slug' => 'hadiah',
            'name' => 'Hadiah',
            'description' => 'Divisi hadiah',
        ]);
        $divPerl = Division::create([
            'event_period_id' => $this->period->id,
            'slug' => 'perlengkapan',
            'name' => 'Perlengkapan',
            'description' => 'Divisi perlengkapan',
        ]);

        $mkUser = function (string $name, string $email, string $role, ?Division $div = null): User {
            $u = User::create(['name' => $name, 'email' => $email, 'password' => 'Hardening#2027', 'is_active' => true]);
            CommitteeMember::create([
                'event_period_id' => $this->period->id,
                'user_id' => $u->id,
                'role' => $role,
                'division_id' => $div?->id,
                'is_active' => true,
            ]);
            return $u;
        };

        $this->ketua = $mkUser('Ketua Uji', 'ketua.h@rt03.test', 'ketua');
        $this->wakil = $mkUser('Wakil Uji', 'wakil.h@rt03.test', 'wakil');
        $this->bendahara = $mkUser('Bendahara Uji', 'bend.h@rt03.test', 'bendahara');
        $this->sekretaris = $mkUser('Sekretaris Uji', 'sek.h@rt03.test', 'sekretaris');
        $this->koord = $mkUser('Koord Lomba', 'koord.h@rt03.test', 'koordinator', $this->divLomba);
        $this->mentor = $mkUser('Mentor Uji', 'mentor.h@rt03.test', 'mentor');

        CommitteeMember::create(['event_period_id' => $this->period->id, 'user_id' => $this->ketua->id, 'role' => 'koordinator', 'division_id' => $divHadiah->id, 'is_active' => true]);
        CommitteeMember::create(['event_period_id' => $this->period->id, 'user_id' => $this->ketua->id, 'role' => 'koordinator', 'division_id' => $divPerl->id, 'is_active' => true]);
    }

    public function test_scenario_a_concurrent_expense_review_allows_single_decision_only(): void
    {
        $req = ExpenseRequest::create([
            'event_period_id' => $this->period->id,
            'division_id' => $this->divLomba->id,
            'requested_by' => $this->koord->id,
            'title' => 'Pengajuan Uji Konkurensi',
            'amount_requested' => 500000,
            'status' => 'pending',
        ]);

        // Ketua approves first
        $this->actingAs($this->ketua)
            ->patch(route('expenses.review', $req), ['status' => 'approved', 'review_note' => 'Setuju Ketua'])
            ->assertRedirect();

        // Wakil tries to reject the exact same request immediately after -> must be rejected (422)
        $this->actingAs($this->wakil)
            ->patch(route('expenses.review', $req), ['status' => 'rejected', 'review_note' => 'Tolak Wakil'])
            ->assertStatus(422);

        $req->refresh();
        $this->assertSame('approved', $req->status);
        $this->assertSame($this->ketua->id, $req->reviewed_by);
    }

    public function test_scenario_d_and_e_prize_and_inventory_stock_never_go_negative(): void
    {
        $prize = Prize::create([
            'event_period_id' => $this->period->id,
            'created_by' => $this->ketua->id,
            'title' => 'Piala Uji Stok',
            'quantity' => 3,
            'distributed_quantity' => 0,
        ]);

        $this->actingAs($this->ketua)
            ->post(route('prizes.distribute', $prize), ['recipient_name' => 'Juara 1', 'quantity' => 2])
            ->assertRedirect();

        // Second distribution requesting 2 more (exceeds remaining 1) -> must be rejected
        $this->actingAs($this->ketua)
            ->post(route('prizes.distribute', $prize), ['recipient_name' => 'Juara 2', 'quantity' => 2])
            ->assertSessionHasErrors();

        $prize->refresh();
        $this->assertSame(2, (int) $prize->distributed_quantity);
        $this->assertGreaterThanOrEqual(0, $prize->quantity - $prize->distributed_quantity);

        $inv = InventoryItem::create([
            'event_period_id' => $this->period->id,
            'created_by' => $this->ketua->id,
            'name' => 'Mic Wireless Uji',
            'quantity_total' => 2,
            'quantity_in_use' => 0,
        ]);

        $this->actingAs($this->ketua)
            ->post(route('inventory.move', $inv), ['movement_type' => 'borrow', 'quantity' => 2, 'notes' => 'Dipakai'])
            ->assertRedirect();

        // Second borrow when 0 available -> rejected
        $this->actingAs($this->ketua)
            ->post(route('inventory.move', $inv), ['movement_type' => 'borrow', 'quantity' => 1, 'notes' => 'Lebih'])
            ->assertSessionHasErrors();

        $inv->refresh();
        $this->assertSame(2, (int) $inv->quantity_in_use);
        $this->assertSame(0, $inv->quantity_total - $inv->quantity_in_use);
    }

    public function test_scenario_f_identical_filename_uploads_do_not_overwrite_each_other(): void
    {
        $f1 = UploadedFile::fake()->create('surat-rapat.pdf', 12, 'application/pdf');
        $f2 = UploadedFile::fake()->create('surat-rapat.pdf', 18, 'application/pdf');

        $this->actingAs($this->sekretaris)->post(route('documents.store'), [
            'title' => 'Surat Rapat 1',
            'document_type' => 'surat',
            'file' => $f1,
        ])->assertRedirect();

        $this->actingAs($this->ketua)->post(route('documents.store'), [
            'title' => 'Surat Rapat 2',
            'document_type' => 'surat',
            'file' => $f2,
        ])->assertRedirect();

        $docs = Document::orderBy('id')->get();
        $this->assertCount(2, $docs);
        $this->assertNotSame($docs[0]->file_path, $docs[1]->file_path);
        Storage::disk(PrivateStorage::diskName())->assertExists($docs[0]->file_path);
        Storage::disk(PrivateStorage::diskName())->assertExists($docs[1]->file_path);
    }

    public function test_finance_invalid_proof_leaves_no_partial_transaction_and_mentor_can_submit_feedback(): void
    {
        // Invalid .txt proof must fail validation with zero transaction created
        $badFile = UploadedFile::fake()->create('catatan.txt', 4, 'text/plain');
        $this->actingAs($this->bendahara)->post(route('finance.store'), [
            'transaction_type' => 'expense',
            'transaction_date' => '2027-07-01',
            'title' => 'Pengeluaran Bukti Tidak Valid',
            'amount' => 150000,
            'proof' => $badFile,
        ])->assertSessionHasErrors('proof');

        $this->assertSame(0, FinancialTransaction::count());

        // Mentor can submit feedback via Ruang Mentor and Ketua can read it
        $this->actingAs($this->mentor)->post(route('mentor.store'), [
            'division_id' => $this->divLomba->id,
            'feedback_text' => 'Arahan mentor: cek kesiapan lapangan H-2.',
        ])->assertRedirect();

        $this->assertSame(1, MentorFeedback::count());
        $this->actingAs($this->ketua)->get(route('mentor.index'))
            ->assertOk()
            ->assertSee('Arahan mentor: cek kesiapan lapangan H-2.');
    }
}
