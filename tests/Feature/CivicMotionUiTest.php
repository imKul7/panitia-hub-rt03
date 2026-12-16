<?php

namespace Tests\Feature;

use App\Models\{CommitteeMember, EventPeriod, User};
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CivicMotionUiTest extends TestCase
{
    use RefreshDatabase;

    private function makeUserWithRole(EventPeriod $period, string $role): User
    {
        $user = User::create([
            'name' => ucfirst($role).' UI Test',
            'email' => uniqid($role.'_ui_', true).'@example.test',
            'password' => 'PasswordAman2027',
            'is_active' => true,
        ]);
        CommitteeMember::create([
            'event_period_id' => $period->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);
        return $user;
    }

    public function test_public_portal_and_login_mount_theme_init_preferences_and_bottom_nav(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->get('/')
            ->assertOk()
            ->assertSee('js/rt03-theme-init.js', false)
            ->assertSee('data-rt03-theme-option="dark"', false)
            ->assertSee('data-rt03-sound-toggle', false)
            ->assertSee('data-rt03-public-bottom-nav', false)
            ->assertSee('id="rt03-public-more-sheet"', false)
            ->assertSee('rt03-civic-ribbon', false);

        $this->get('/login')
            ->assertOk()
            ->assertSee('js/rt03-theme-init.js', false)
            ->assertSee('data-rt03-theme-option="dark"', false)
            ->assertSee('data-rt03-sound-toggle', false);
    }

    public function test_workspace_bottom_nav_respects_role_permissions_and_keeps_csrf_logout(): void
    {
        $this->seed(DatabaseSeeder::class);
        $period = EventPeriod::where('status', 'active')->firstOrFail();

        $mentor = $this->makeUserWithRole($period, 'mentor');
        $this->actingAs($mentor)->get('/app')
            ->assertOk()
            ->assertSee('js/rt03-theme-init.js', false)
            ->assertSee('data-rt03-workspace-bottom-nav', false)
            ->assertSee('id="rt03-workspace-more-sheet"', false)
            ->assertSee('data-rt03-theme-option="dark"', false)
            ->assertSee('data-rt03-sound-toggle', false)
            ->assertDontSee('/app/keuangan', false)
            ->assertDontSee('/app/periode', false);

        $bendahara = $this->makeUserWithRole($period, 'bendahara');
        $this->actingAs($bendahara)->get('/app')
            ->assertOk()
            ->assertSee('Kas — Keuangan')
            ->assertSee('Dana — Pengajuan Dana')
            ->assertDontSee('/app/periode', false);
    }
}
