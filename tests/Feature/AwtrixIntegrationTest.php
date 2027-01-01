<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Services\AwtrixMqttCredentialsService;
use App\Services\AwtrixMqttService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AwtrixIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_awtrix_password_is_encrypted_and_hidden_in_api(): void
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        $user->awtrix_mqtt_password = 'secret';
        $user->save();

        $this->assertNotSame('secret', $user->getRawOriginal('awtrix_mqtt_password'));

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/dev/awtrix');

        $response->assertStatus(200);
        $response->assertJsonPath('has_password', true);
        $response->assertJsonMissing(['awtrix_mqtt_password']);
    }

    public function test_generate_creates_credentials_and_returns_password(): void
    {
        $credentials = $this->mock(AwtrixMqttCredentialsService::class);
        $credentials->shouldReceive('upsert')->andReturn(['success' => true]);

        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/dev/awtrix/generate');

        $response->assertStatus(200);
        $response->assertJsonStructure(['broker', 'port', 'tls', 'username', 'password', 'prefix']);

        $user->refresh();
        $this->assertNotEmpty($user->awtrix_mqtt_username);
        $this->assertNotEmpty($user->awtrix_mqtt_prefix);
        $this->assertNotSame($response->json('password'), $user->getRawOriginal('awtrix_mqtt_password'));
    }

    public function test_update_rejects_invalid_prefix(): void
    {
        $user = User::factory()->create([
            'awtrix_mqtt_username' => 'dev_1',
            'awtrix_mqtt_password' => 'secret',
            'awtrix_mqtt_prefix' => 'awtrix_dev_1',
        ]);
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        Sanctum::actingAs($user);
        $response = $this->putJson('/api/dev/awtrix', [
            'prefix' => 'bad/prefix',
        ]);

        $response->assertStatus(422);
    }

    public function test_update_blocks_enable_without_credentials(): void
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        Sanctum::actingAs($user);
        $response = $this->putJson('/api/dev/awtrix', [
            'enabled' => true,
        ]);

        $response->assertStatus(422);
    }

    public function test_test_endpoint_requires_credentials(): void
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/dev/awtrix/test');

        $response->assertStatus(422);
    }

    public function test_awtrix_command_updates_status_on_success(): void
    {
        $mqtt = $this->mock(AwtrixMqttService::class);
        $mqtt->shouldReceive('publish')->andReturn(['success' => true]);

        $user = User::factory()->create([
            'awtrix_mqtt_username' => 'dev_1',
            'awtrix_mqtt_password' => 'secret',
            'awtrix_mqtt_prefix' => 'awtrix_dev_1',
            'awtrix_mqtt_enabled' => true,
            'awtrix_mqtt_last_error' => 'old error',
        ]);
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        $this->artisan('watchapps:push-awtrix-income')->assertExitCode(0);

        $user->refresh();
        $this->assertNotNull($user->awtrix_mqtt_last_pushed_at);
        $this->assertNull($user->awtrix_mqtt_last_error);
    }

    public function test_awtrix_command_stores_error_on_failure(): void
    {
        $mqtt = $this->mock(AwtrixMqttService::class);
        $mqtt->shouldReceive('publish')->andReturn([
            'success' => false,
            'message' => 'fail',
        ]);

        $user = User::factory()->create([
            'awtrix_mqtt_username' => 'dev_1',
            'awtrix_mqtt_password' => 'secret',
            'awtrix_mqtt_prefix' => 'awtrix_dev_1',
            'awtrix_mqtt_enabled' => true,
        ]);
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        $this->artisan('watchapps:push-awtrix-income')->assertExitCode(0);

        $user->refresh();
        $this->assertNotNull($user->awtrix_mqtt_last_error);
    }
}
