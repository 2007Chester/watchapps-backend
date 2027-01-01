<?php

namespace Tests\Feature;

use App\Mail\DiscountNotification;
use App\Mail\EditorChoiceWatchfaceNotification;
use App\Mail\MonthlyBestWatchfaceNotification;
use App\Mail\NewWatchfaceNotification;
use App\Mail\WeeklyBestWatchfaceNotification;
use App\Models\User;
use App\Models\Watchface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MarketingEmailTextTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_plaintext_templates_exist_for_marketing_mailables(): void
    {
        foreach ([
            'emails.discount-text',
            'emails.new-watchface-text',
            'emails.weekly-best-watchface-text',
            'emails.monthly-best-watchface-text',
            'emails.editor-choice-watchface-text',
            'emails.app-announcement-text',
        ] as $view) {
            $this->assertTrue(view()->exists($view), "Отсутствует plaintext-шаблон {$view}");
        }
    }

    public function test_app_announcement_mailable_renders_html_and_text(): void
    {
        $mailable = new \App\Mail\AppAnnouncementNotification(
            headline: 'В Watch Apps появился раздел «Обзоры»',
            intro: 'Фото и короткие видео циферблатов на реальных часах.',
            imageUrl: 'https://watchapps.ru/storage/uploads/broadcasts/showcases-promo-20260915.jpg',
            ctaUrl: 'https://watchapps.ru/showcases',
            ctaLabel: 'Открыть «Обзоры»',
            featuresTitle: 'В разделе «Обзоры» вы можете:',
            features: [
                'смотреть фото и короткие видео циферблатов на реальных часах',
                'публиковать свои обзоры к скачанным циферблатам',
            ],
            footerNote: 'Сначала обновите приложение в Google Play.',
            imageAlt: 'Обзоры',
        );

        $this->assertSame('emails.app-announcement-text', $mailable->content()->text);
        $this->assertMailRenders($mailable, 'Обзоры');
    }

    public function test_discount_mailable_renders_html_and_text(): void
    {
        [$developer, $watchface] = $this->makeDiscountedWatchface();
        $mailable = new DiscountNotification($watchface, $developer);

        $this->assertSame('emails.discount-text', $mailable->content()->text);
        $this->assertMailRenders($mailable, 'Aurora Face');
    }

    public function test_new_watchface_mailable_renders_html_and_text(): void
    {
        [$developer, $watchface] = $this->makeWatchface();
        $mailable = new NewWatchfaceNotification($watchface, $developer);

        $this->assertSame('emails.new-watchface-text', $mailable->content()->text);
        $this->assertMailRenders($mailable, $watchface->title);
    }

    public function test_html_mail_keeps_description_line_breaks(): void
    {
        [$developer, $watchface] = $this->makeWatchface();
        $watchface->update([
            'description' => "Первая строка описания\nВторая строка",
        ]);

        $mailable = new NewWatchfaceNotification($watchface->fresh(), $developer);
        $html = $mailable->render();

        $this->assertStringContainsString('Первая строка описания<br />', $html);
        $this->assertStringContainsString('Вторая строка', $html);
        $mailable->assertSeeInText('Вторая строка');
    }

    public function test_weekly_best_mailable_renders_html_and_text(): void
    {
        [$developer, $watchface] = $this->makeWatchface();
        $mailable = new WeeklyBestWatchfaceNotification(
            $watchface,
            $developer,
            '11–17 августа',
            'https://watchapps.ru/storage/uploads/preview.png'
        );

        $this->assertSame('emails.weekly-best-watchface-text', $mailable->content()->text);
        $this->assertMailRenders($mailable, 'Лучший циферблат недели');
    }

    public function test_monthly_best_mailable_renders_html_and_text(): void
    {
        [$developer, $watchface] = $this->makeWatchface();
        $mailable = new MonthlyBestWatchfaceNotification(
            $watchface,
            $developer,
            'июль 2026',
            'https://watchapps.ru/storage/uploads/preview.png'
        );

        $this->assertSame('emails.monthly-best-watchface-text', $mailable->content()->text);
        $this->assertMailRenders($mailable, 'Лучший циферблат месяца');
    }

    public function test_editor_choice_mailable_renders_html_and_text(): void
    {
        [$developer, $watchface] = $this->makeWatchface();
        $mailable = new EditorChoiceWatchfaceNotification(
            $watchface,
            $developer,
            'https://watchapps.ru/storage/uploads/preview.png',
            42
        );

        $this->assertSame('emails.editor-choice-watchface-text', $mailable->content()->text);
        $this->assertMailRenders($mailable, 'Выбор редакции');
    }

    /**
     * Реальная отправка через array-mailer рендерит HTML и plaintext.
     * Mail::fake() шаблоны не проверяет — именно поэтому отсутствующие *-text раньше не ловились.
     */
    private function assertMailRenders(object $mailable, string $needle): void
    {
        Mail::to('subscriber@example.com')->send($mailable);

        $mailable->assertSeeInHtml($needle);
        $mailable->assertSeeInText($needle);
    }

    /**
     * @return array{0: User, 1: Watchface}
     */
    private function makeWatchface(): array
    {
        $developer = User::factory()->create([
            'name' => 'Тестовый разработчик',
            'brand_name' => 'Test Studio',
        ]);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Aurora Face',
            'slug' => 'aurora-face-'.uniqid(),
            'description' => 'Тестовое описание циферблата',
            'price' => 199,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        return [$developer, $watchface];
    }

    /**
     * @return array{0: User, 1: Watchface}
     */
    private function makeDiscountedWatchface(): array
    {
        [$developer, $watchface] = $this->makeWatchface();
        $watchface->update([
            'discount_price' => 139,
            'discount_percent' => 30,
        ]);

        return [$developer, $watchface->fresh()];
    }
}
