<?php

namespace Tests\Feature;

use App\Models\{CommitteeMember, Document, EventPeriod, FinancialTransaction, GalleryItem, Prize, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AuditSecurityPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(): User
    {
        return User::create([
            'name' => 'Super Admin Audit',
            'email' => 'admin-audit@example.test',
            'password' => 'PasswordAman123',
            'is_super_admin' => true,
            'is_active' => true,
        ]);
    }

    public function test_mentor_cannot_submit_empty_division_note_and_gets_403(): void
    {
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $mentor = User::create([
            'name' => 'Mentor Audit',
            'email' => 'mentor-audit@example.test',
            'password' => 'PasswordAman123',
            'is_active' => true,
        ]);
        CommitteeMember::create([
            'event_period_id' => $period->id,
            'user_id' => $mentor->id,
            'role' => 'mentor',
            'is_active' => true,
        ]);

        $this->actingAs($mentor)
            ->post(route('notes.store'), [])
            ->assertForbidden();
    }

    public function test_foreign_storage_paths_are_rejected_for_gallery_documents_and_finance(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $admin = $this->createSuperAdmin();

        Storage::disk('local')->put('secrets/private.txt', 'sensitive');

        $gallery = GalleryItem::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Path Traversal Test',
            'file_path' => 'secrets/private.txt',
            'mime_type' => 'image/jpeg',
            'consent_confirmed' => true,
            'is_published' => true,
        ]);
        $this->get(route('gallery.photo', $gallery))->assertNotFound();

        $doc = Document::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Traversal Doc',
            'document_type' => 'surat',
            'file_path' => 'private/documents/'.$period->id.'/../../secrets/private.txt',
            'original_name' => 'doc.pdf',
        ]);
        $this->actingAs($admin)->get(route('documents.download', $doc))->assertNotFound();

        $tx = FinancialTransaction::create([
            'event_period_id' => $period->id,
            'created_by' => $admin->id,
            'transaction_type' => 'expense',
            'title' => 'Traversal Proof',
            'amount' => 10000,
            'transaction_date' => now()->toDateString(),
            'proof_file' => 'secrets/private.txt',
            'proof_name' => 'bukti.pdf',
        ]);
        $this->actingAs($admin)->get(route('finance.proof', $tx))->assertNotFound();
    }

    public function test_exhausted_prize_hides_distribution_form_and_shows_stock_exhausted(): void
    {
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $admin = $this->createSuperAdmin();

        Prize::create([
            'event_period_id' => $period->id,
            'created_by' => $admin->id,
            'title' => 'Piala Habis',
            'quantity' => 2,
            'distributed_quantity' => 2,
        ]);

        $this->actingAs($admin)
            ->get(route('prizes.index'))
            ->assertOk()
            ->assertSee('Stok habis')
            ->assertDontSee('max="0"', false);
    }

    public function test_unpublished_gallery_photo_is_not_cached_and_immediately_returns_404(): void
    {
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();
        $admin = $this->createSuperAdmin();

        $path = 'private/gallery/'.$period->id.'/warga.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Storage::disk('local')->put($path, $png);

        $item = GalleryItem::create([
            'event_period_id' => $period->id,
            'uploaded_by' => $admin->id,
            'title' => 'Foto Warga',
            'file_path' => $path,
            'mime_type' => 'image/png',
            'consent_confirmed' => true,
            'is_published' => true,
        ]);

        $response = $this->get(route('gallery.photo', $item))->assertOk();
        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);

        $item->update(['is_published' => false]);
        $this->get(route('gallery.photo', $item))->assertNotFound();
    }

    public function test_account_avatar_uses_no_inline_onerror_handler(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = $this->createSuperAdmin();
        $admin->update(['avatar_path' => 'avatars/'.$admin->id.'/photo.jpg']);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('onerror="this.remove()"', false);
    }
}
