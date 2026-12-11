<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class SecurityControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_response_applies_browser_controls_and_disallows_cross_origin_reading(): void
    {
        $this->withHeader('Origin', 'https://other.example')->get('/login')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_login_scopes_session_and_csrf_cookies_to_the_current_host(): void
    {
        $response = $this->get('/login')->assertOk();

        foreach ([config('session.cookie'), 'XSRF-TOKEN'] as $name) {
            $response->assertCookie($name);
            $this->assertNull($response->getCookie($name, false)->getDomain());
        }
    }

    public function test_upgrade_preserves_passwords_and_revokes_pending_database_sessions(): void
    {
        $migration = require database_path('migrations/2026_11_27_000000_secure_pending_accounts.php');
        $migration->down();
        $user = User::factory()->create(['must_change_password' => true]);
        $existing = User::factory()->create(['must_change_password' => false]);
        config(['session.driver' => 'database']);
        foreach ([$user, $existing] as $account) {
            \Illuminate\Support\Facades\DB::table('sessions')->insert([
                'id' => 'session-'.$account->id, 'user_id' => $account->id,
                'payload' => '', 'last_activity' => time(),
            ]);
        }

        $migration->up();
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertSame($existing->password, $existing->fresh()->password);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $existing->id]);
    }

    public function test_recovery_requests_are_limited(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->post('/forgot-password', ['username' => 'absent'])->assertRedirect();
        }
        $this->post('/forgot-password', ['username' => 'absent'])->assertStatus(429);
    }

    public function test_login_authorizes_its_scripts_with_a_new_nonce_on_each_response(): void
    {
        $nonces = [];
        for ($i = 0; $i < 2; $i++) {
            $response = $this->get('/login')->assertOk();
            $policy = $response->headers->get('Content-Security-Policy');
            $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([^']+)';/", $policy);
            preg_match("/'nonce-([^']+)'/", $policy, $match);
            $nonces[] = $match[1];
            $this->assertStringContainsString("script-src-attr 'none'", $policy);
            preg_match_all('/<script\b[^>]*>/i', $response->getContent(), $scripts);
            $this->assertNotEmpty($scripts[0]);
            foreach ($scripts[0] as $tag) {
                $this->assertStringContainsString('nonce="'.$match[1].'"', $tag);
            }
        }
        $this->assertNotSame($nonces[0], $nonces[1]);
    }

    public function test_consumed_and_disabled_verification_links_cannot_create_sessions(): void
    {
        foreach ([['email_verified_at' => now()], ['email_verified_at' => null, 'deactivated_at' => now()]] as $state) {
            $user = User::factory()->create($state + ['is_active' => false]);
            $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
                'id' => $user->id, 'hash' => sha1($user->email),
            ]);
            $this->get($url)->assertRedirect(route('login'));
            $this->assertGuest();
            $this->assertFalse($user->fresh()->is_active);
        }
    }

    public function test_an_established_account_cannot_use_the_initial_password_form(): void
    {
        $user = User::factory()->create(['must_change_password' => false, 'is_active' => true]);
        $this->actingAs($user)->post('/force-password', [
            'password' => 'example-secret', 'password_confirmation' => 'example-secret',
        ])->assertForbidden();
        $this->assertSame($user->password, $user->fresh()->password);
    }
}
