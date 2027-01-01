<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Support\WatchfaceLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserCountryPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_allows_missing_country_temporarily(): void
    {
        $this->postJson('/api/auth/register', $this->registerPayload(['country_code' => null]))
            ->assertCreated()
            ->assertJsonPath('user.country_code', null);

        $this->assertDatabaseHas('users', [
            'email' => 'country-user@example.com',
            'country_code' => null,
        ]);

        $this->postJson('/api/auth/register', $this->registerPayload([
            'email' => 'country-invalid@example.com',
            'country_code' => 'XO',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['country_code']);

        $this->postJson('/api/auth/register', $this->registerPayload([
            'email' => 'country-bad@example.com',
            'country_code' => 'QQ1',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['country_code']);

        $this->assertSame('DE', WatchfaceLocale::normalizeCountry('de'));
        $this->assertTrue(WatchfaceLocale::isValidUserCountry('DE'));
        $this->assertFalse(WatchfaceLocale::isValidUserCountry('XO'));
    }

    public function test_register_saves_country_when_provided(): void
    {
        $this->postJson('/api/auth/register', $this->registerPayload([
            'email' => 'country-with@example.com',
            'country_code' => 'US',
        ]))
            ->assertCreated()
            ->assertJsonPath('user.country_code', 'US');
    }

    public function test_user_can_change_country_in_profile(): void
    {
        $user = User::factory()->create(['country_code' => 'RU']);
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/profile', ['country_code' => 'US'])
            ->assertOk()
            ->assertJsonPath('user.country_code', 'US');

        $this->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('country_code', 'US');
    }

    public function test_authenticated_catalog_uses_profile_country_over_header(): void
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Germany Only',
            'slug' => 'germany-only-'.uniqid(),
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);
        $watchface->countries()->create(['country_code' => 'DE']);

        $user = User::factory()->create(['country_code' => 'DE']);
        Sanctum::actingAs($user);

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);

        $user->update(['country_code' => 'US']);

        $this->withHeaders(['X-Country' => 'DE'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();
    }

    public function test_user_without_saved_country_uses_device_region(): void
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Germany Only Auto',
            'slug' => 'germany-only-auto-'.uniqid(),
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);
        $watchface->countries()->create(['country_code' => 'DE']);

        $user = User::factory()->create(['country_code' => null]);
        Sanctum::actingAs($user);

        $this->withHeaders(['X-Country' => 'DE'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();

        $this->putJson('/api/auth/profile', ['country_code' => 'DE'])
            ->assertOk()
            ->assertJsonPath('user.country_code', 'DE');

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk();
    }

    public function test_guest_catalog_still_uses_x_country_header(): void
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'US Only',
            'slug' => 'us-only-'.uniqid(),
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);
        $watchface->countries()->create(['country_code' => 'US']);

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk();

        $this->withHeaders(['X-Country' => WatchfaceLocale::DEFAULT_COUNTRY])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();
    }

    public function test_developer_register_allows_missing_country_temporarily(): void
    {
        $this->postJson('/api/auth/register', $this->registerPayload([
            'email' => 'dev-country@example.com',
            'role' => 'developer',
            'country_code' => null,
        ]))
            ->assertCreated()
            ->assertJsonPath('user.country_code', null);
    }

    public function test_confirm_add_developer_role_requires_country_when_missing(): void
    {
        $user = User::factory()->create([
            'email' => 'user-to-dev@example.com',
            'password' => bcrypt('secret1'),
            'country_code' => null,
        ]);
        UserRole::create(['user_id' => $user->id, 'role' => 'user']);

        $this->postJson('/api/auth/confirm-add-role', [
            'email' => 'user-to-dev@example.com',
            'password' => 'secret1',
            'role' => 'developer',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['country_code']);

        $this->assertFalse($user->fresh()->roles()->where('role', 'developer')->exists());
    }

    public function test_developer_onboarding_saves_country(): void
    {
        $developer = User::factory()->create(['country_code' => null]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);

        $this->putJson('/api/dev/onboarding', ['country_code' => 'FR'])
            ->assertOk()
            ->assertJsonPath('user.country_code', 'FR');

        $this->assertSame('FR', $developer->fresh()->country_code);

        $developer->update(['country_code' => null]);

        $this->postJson('/api/dev/onboarding/complete')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['country_code']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Country User',
            'email' => 'country-user@example.com',
            'password' => 'secret1',
            'password_confirmation' => 'secret1',
            'role' => 'user',
            'country_code' => 'RU',
        ], $overrides);
    }
}
