<?php

namespace Tests\Feature;

use App\Models\EmailVerificationToken;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_verification_respects_cooldown(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email_verified_at' => null]);
        Sanctum::actingAs($user);

        $this->postJson('/api/auth/send-verification')->assertOk();

        $this->postJson('/api/auth/send-verification')
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'cooldown');
    }

    public function test_registration_reports_verification_email_failure(): void
    {
        $this->mock(EmailVerificationService::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andReturn([
                'sent' => false,
                'message' => 'Сейчас недоступна отправка писем.',
                'error_code' => 'mail_rate_limit',
                'http_status' => 503,
            ]);
        });

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Test User',
            'email' => 'new-user@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'user',
        ]);

        $response->assertCreated()
            ->assertJsonPath('verification_email_sent', false)
            ->assertJsonPath('verification_email_error_code', 'mail_rate_limit');
    }

    public function test_json_verify_confirms_email_and_consumes_token(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $token = 'valid-token-'.str_repeat('a', 48);
        EmailVerificationToken::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'created_at' => now(),
        ]);

        $response = $this->getJson("/api/auth/verify/{$token}");

        $response->assertOk()
            ->assertJson([
                'status' => 'success',
                'code' => 'verified',
            ]);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_tokens', [
            'token' => $token,
        ]);
    }

    public function test_json_verify_returns_error_for_invalid_token_without_false_success(): void
    {
        $response = $this->getJson('/api/auth/verify/not-a-real-token');

        $response->assertStatus(400)
            ->assertJson([
                'status' => 'error',
                'code' => 'invalid_token',
            ]);
    }

    public function test_json_verify_returns_error_for_expired_token(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $token = 'expired-token-'.str_repeat('b', 48);
        EmailVerificationToken::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'created_at' => Carbon::now()->subHours(25),
        ]);

        $response = $this->getJson("/api/auth/verify/{$token}");

        $response->assertStatus(400)
            ->assertJson([
                'status' => 'error',
                'code' => 'expired_token',
            ]);

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseMissing('email_verification_tokens', [
            'token' => $token,
        ]);
    }

    public function test_browser_redirect_uses_error_query_for_invalid_token(): void
    {
        $response = $this->get('/api/auth/verify/not-a-real-token');

        $response->assertRedirect();
        $this->assertStringContainsString('error=invalid_token', $response->headers->get('Location'));
    }
}
