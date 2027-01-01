<?php

namespace Tests\Feature;

use App\Models\InAppMessage;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InAppMessageTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    public function test_admin_can_crud_in_app_messages(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $create = $this->postJson('/api/admin/in-app-messages', [
            'title' => 'Привет',
            'body' => 'Текст сообщения',
            'audience' => 'all',
            'priority' => 10,
            'is_active' => true,
            'cta_label' => 'Открыть',
            'cta_url' => 'https://watchapps.ru',
        ]);
        $create->assertCreated()
            ->assertJsonPath('item.title', 'Привет')
            ->assertJsonPath('item.audience', 'all');

        $id = $create->json('item.id');

        $list = $this->getJson('/api/admin/in-app-messages');
        $list->assertOk()->assertJsonCount(1, 'data');

        $update = $this->putJson('/api/admin/in-app-messages/'.$id, [
            'title' => 'Обновлено',
            'priority' => 20,
        ]);
        $update->assertOk()->assertJsonPath('item.title', 'Обновлено');

        $delete = $this->deleteJson('/api/admin/in-app-messages/'.$id);
        $delete->assertOk();
        $this->assertSame(0, InAppMessage::query()->count());
    }

    public function test_guest_sees_all_audience_message(): void
    {
        InAppMessage::create([
            'title' => 'Для всех',
            'body' => 'Hello',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 1,
        ]);
        InAppMessage::create([
            'title' => 'Только auth',
            'body' => 'Auth',
            'audience' => InAppMessage::AUDIENCE_AUTH,
            'is_active' => true,
            'priority' => 100,
        ]);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.title', 'Для всех');
    }

    public function test_auth_user_sees_auth_audience_over_all_by_priority(): void
    {
        InAppMessage::create([
            'title' => 'Для всех',
            'body' => 'Hello',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 1,
        ]);
        InAppMessage::create([
            'title' => 'Для авторизованных',
            'body' => 'Auth',
            'audience' => InAppMessage::AUDIENCE_AUTH,
            'is_active' => true,
            'priority' => 50,
        ]);

        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.title', 'Для авторизованных');
    }

    public function test_vip_user_sees_vip_message(): void
    {
        InAppMessage::create([
            'title' => 'VIP only',
            'body' => 'Vip',
            'audience' => InAppMessage::AUDIENCE_VIP,
            'is_active' => true,
            'priority' => 10,
        ]);

        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.title', 'VIP only');
    }

    public function test_non_vip_does_not_see_vip_message(): void
    {
        InAppMessage::create([
            'title' => 'VIP only',
            'body' => 'Vip',
            'audience' => InAppMessage::AUDIENCE_VIP,
            'is_active' => true,
            'priority' => 10,
        ]);

        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item', null);
    }

    public function test_inactive_and_expired_not_returned(): void
    {
        InAppMessage::create([
            'title' => 'Off',
            'body' => 'x',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => false,
            'priority' => 100,
        ]);
        InAppMessage::create([
            'title' => 'Expired',
            'body' => 'x',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 90,
            'active_until' => now()->subDay(),
        ]);
        InAppMessage::create([
            'title' => 'Future',
            'body' => 'x',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 80,
            'active_from' => now()->addDay(),
        ]);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item', null);
    }

    public function test_dismiss_hides_message_for_user(): void
    {
        $msg = InAppMessage::create([
            'title' => 'Раз',
            'body' => 'Два',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 1,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.id', $msg->id);

        $this->postJson('/api/in-app-messages/'.$msg->id.'/dismiss')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item', null);
    }

    public function test_self_audience_only_for_target_admin(): void
    {
        $admin = $this->createAdmin();
        $other = User::factory()->create();

        Sanctum::actingAs($admin);
        $create = $this->postJson('/api/admin/in-app-messages', [
            'title' => 'Тест себе',
            'body' => 'Только я',
            'audience' => 'self',
            'is_active' => true,
            'priority' => 100,
        ]);
        $create->assertCreated()
            ->assertJsonPath('item.audience', 'self')
            ->assertJsonPath('item.target_user_id', $admin->id);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.title', 'Тест себе');

        Sanctum::actingAs($other);
        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item', null);
    }

    public function test_guest_does_not_see_self_audience(): void
    {
        $admin = $this->createAdmin();
        InAppMessage::create([
            'title' => 'Тест себе',
            'body' => 'x',
            'audience' => InAppMessage::AUDIENCE_SELF,
            'target_user_id' => $admin->id,
            'is_active' => true,
            'priority' => 100,
        ]);

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item', null);
    }

    public function test_update_self_message_clears_dismissal_for_target(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $msg = InAppMessage::create([
            'title' => 'Тест',
            'body' => 'x',
            'audience' => InAppMessage::AUDIENCE_SELF,
            'target_user_id' => $admin->id,
            'is_active' => true,
            'priority' => 1,
        ]);

        $this->postJson('/api/in-app-messages/'.$msg->id.'/dismiss')->assertOk();
        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item', null);

        $this->putJson('/api/admin/in-app-messages/'.$msg->id, [
            'body' => 'обновлено',
        ])->assertOk();

        $this->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.id', $msg->id);
    }

    public function test_guest_cannot_dismiss(): void
    {
        $msg = InAppMessage::create([
            'title' => 'Раз',
            'body' => 'Два',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 1,
        ]);

        $this->postJson('/api/in-app-messages/'.$msg->id.'/dismiss')
            ->assertStatus(401);
    }

    public function test_funnel_stats_unique_per_actor(): void
    {
        $msg = InAppMessage::create([
            'title' => 'Стата',
            'body' => 'x',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 1,
        ]);

        $this->withHeader('X-Client-Id', 'device-a')
            ->getJson('/api/in-app-messages/active')
            ->assertOk()
            ->assertJsonPath('item.id', $msg->id);

        $this->withHeader('X-Client-Id', 'device-a')
            ->getJson('/api/in-app-messages/active')
            ->assertOk();

        $this->withHeader('X-Client-Id', 'device-b')
            ->getJson('/api/in-app-messages/active')
            ->assertOk();

        $this->withHeader('X-Client-Id', 'device-a')
            ->postJson('/api/in-app-messages/'.$msg->id.'/event', ['event' => 'viewed'])
            ->assertOk();
        $this->withHeader('X-Client-Id', 'device-a')
            ->postJson('/api/in-app-messages/'.$msg->id.'/event', ['event' => 'viewed'])
            ->assertOk();
        $this->withHeader('X-Client-Id', 'device-b')
            ->postJson('/api/in-app-messages/'.$msg->id.'/event', ['event' => 'viewed'])
            ->assertOk();

        $this->withHeader('X-Client-Id', 'device-a')
            ->postJson('/api/in-app-messages/'.$msg->id.'/event', ['event' => 'cta'])
            ->assertOk();
        $this->withHeader('X-Client-Id', 'device-b')
            ->postJson('/api/in-app-messages/'.$msg->id.'/event', ['event' => 'closed'])
            ->assertOk();

        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/in-app-messages')
            ->assertOk()
            ->assertJsonPath('data.0.stats.sent', 2)
            ->assertJsonPath('data.0.stats.viewed', 2)
            ->assertJsonPath('data.0.stats.cta', 1)
            ->assertJsonPath('data.0.stats.closed', 1);
    }

    public function test_event_requires_client_id_for_guest(): void
    {
        $msg = InAppMessage::create([
            'title' => 'Раз',
            'body' => 'Два',
            'audience' => InAppMessage::AUDIENCE_ALL,
            'is_active' => true,
            'priority' => 1,
        ]);

        $this->postJson('/api/in-app-messages/'.$msg->id.'/event', ['event' => 'viewed'])
            ->assertStatus(422);
    }
}
