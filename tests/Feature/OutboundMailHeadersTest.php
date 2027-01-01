<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutboundMailHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketing_mail_gets_list_unsubscribe_headers(): void
    {
        config(['mail.admin_address' => 'admin@watchapps.ru']);

        $user = User::factory()->create([
            'email' => 'subscriber@example.com',
        ]);

        Mail::fake();

        // Mail::fake() не вызывает MessageSending с реальным Symfony Email.
        // Проверяем listener напрямую.
        $email = new \Symfony\Component\Mime\Email;
        $email->from('noreply@watchapps.ru');
        $email->to($user->email);
        $email->subject('Скидка 30% на циферблат');
        $email->text('test')->html('<html><body>test</body></html>');
        $email->getHeaders()->addTextHeader('X-WatchApps-Marketing', '1');

        $event = new \Illuminate\Mail\Events\MessageSending($email);
        app(\App\Listeners\ImproveOutboundMailHeaders::class)->handle($event);

        $headers = $email->getHeaders();
        $this->assertTrue($headers->has('List-Id'));
        $this->assertTrue($headers->has('List-Unsubscribe'));
        $this->assertTrue($headers->has('List-Unsubscribe-Post'));
        $this->assertTrue($headers->has('Precedence'));
        $this->assertNotEmpty($email->getReplyTo());
        $this->assertStringContainsString('Отписаться от рассылки WatchApps', $email->getHtmlBody());
        $this->assertStringContainsString(URL::signedRoute('email.unsubscribe', ['user' => $user->id]), $email->getTextBody());
    }

    public function test_opt_out_blocks_actual_marketing_transport_and_settings_can_reenable_it(): void
    {
        $user = User::factory()->create(['notification_subscription_method' => 'both']);
        $url = URL::signedRoute('email.unsubscribe', ['user' => $user->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/auth/notification-settings')->assertJsonPath('receive_marketing_emails', true);
        $this->get($url)->assertOk()->assertSee('Отписаться от рассылки WatchApps');
        $this->assertNull($user->fresh()->email_marketing_opted_out_at);
        $this->post($url)->assertOk()->assertSee('Снова включить рассылку можно в настройках приложения WatchApps или на сайте.');
        $user->refresh();
        $this->getJson('/api/auth/notification-settings')
            ->assertJsonPath('receive_marketing_emails', false)
            ->assertJsonPath('notification_subscription_method', 'both');

        $mailer = Mail::mailer('array');
        $mail = fn () => new \App\Mail\AdminAudienceBroadcastMail('Анонс', 'Текст рассылки');
        $this->assertNull($mailer->to($user->email)->send($mail()));
        $this->assertNotNull($mailer->to($user->email)->send(new \App\Mail\ResetPassword('https://watchapps.ru/reset-password')));

        $this->putJson('/api/auth/notification-settings', [
            'notification_subscription_method' => 'both',
        ])->assertJsonPath('receive_marketing_emails', false);
        $this->putJson('/api/auth/notification-settings', [
            'notification_subscription_method' => 'both',
            'receive_marketing_emails' => true,
        ])->assertJsonPath('receive_marketing_emails', true);
        $sent = $mailer->to($user->email)->send($mail());
        $this->assertNotNull($sent);
        $this->assertStringContainsString('Отписаться от рассылки WatchApps', $sent->getSymfonySentMessage()->getOriginalMessage()->getHtmlBody());

        $this->putJson('/api/auth/notification-settings', [
            'notification_subscription_method' => 'both',
            'receive_marketing_emails' => false,
        ])->assertJsonPath('receive_marketing_emails', false);
        $this->assertNull($mailer->to($user->email)->send($mail()));

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertContent('OK');
        $this->assertNotNull($user->fresh()->email_marketing_opted_out_at);
        $this->post('/api/email/unsubscribe/'.$user->id)->assertForbidden();
    }

    public function test_transactional_mail_skips_bulk_unsubscribe(): void
    {
        config(['mail.admin_address' => 'admin@watchapps.ru']);

        $email = new \Symfony\Component\Mime\Email;
        $email->from('noreply@watchapps.ru');
        $email->to('user@example.com');
        $email->subject('Подтверждение email — WatchApps');
        $email->text('test');

        $event = new \Illuminate\Mail\Events\MessageSending($email);
        app(\App\Listeners\ImproveOutboundMailHeaders::class)->handle($event);

        $headers = $email->getHeaders();
        $this->assertTrue($headers->has('List-Id'));
        $this->assertTrue($headers->has('X-Mailer'));
        $this->assertFalse($headers->has('List-Unsubscribe'));
        $this->assertFalse($headers->has('Precedence'));
    }
}
