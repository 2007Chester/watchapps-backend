<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Services\WatchfaceService;
use App\Support\WatchfaceLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WatchfaceLocalizationTest extends TestCase
{
    use RefreshDatabase;

    private function developer(): User
    {
        $developer = User::factory()->create([
            'payment_details' => ['card' => '4111111111111111'],
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        return $developer;
    }

    private function createWatchface(User $developer, array $overrides = []): Watchface
    {
        $watchface = Watchface::create(array_merge([
            'developer_id' => $developer->id,
            'title' => 'Русское название',
            'slug' => 'localized-face-'.uniqid(),
            'description' => 'Русское описание',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ], $overrides));

        $watchface->translations()->create([
            'locale' => 'ru',
            'title' => 'Русское название',
            'description' => 'Русское описание',
        ]);
        $watchface->translations()->create([
            'locale' => 'en',
            'title' => 'English title',
            'description' => 'English description',
        ]);

        return $watchface;
    }

    public function test_dev_show_returns_translations_and_countries(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        $watchface->countries()->create(['country_code' => 'DE']);
        Sanctum::actingAs($developer);

        $this->getJson("/api/dev/watchfaces/{$watchface->id}")
            ->assertOk()
            ->assertJsonPath('watchface.title', 'Русское название')
            ->assertJsonPath('success', true);

        $response = $this->getJson("/api/dev/watchfaces/{$watchface->id}");
        $translations = collect($response->json('watchface.translations'));
        $this->assertTrue($translations->contains(fn ($row) => $row['locale'] === 'en' && $row['title'] === 'English title'));
        $this->assertSame(['DE'], collect($response->json('watchface.countries'))->pluck('country_code')->all());
    }

    public function test_catalog_returns_localized_title(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);

        $this->getJson("/api/watchface/{$watchface->slug}", ['X-Locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('title', 'English title')
            ->assertJsonPath('description', 'English description');

        $this->getJson("/api/watchface/{$watchface->slug}", ['X-Locale' => 'de'])
            ->assertOk()
            ->assertJsonPath('title', 'English title');

        $this->getJson("/api/watchface/{$watchface->slug}", ['X-Locale' => 'ru'])
            ->assertOk()
            ->assertJsonPath('title', 'Русское название');

        $this->withHeaders(['X-Country' => 'BR'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('title', 'English title')
            ->assertJsonPath('currency', 'USD');
    }

    public function test_catalog_hides_watchface_outside_selected_countries(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        $watchface->countries()->create(['country_code' => 'DE']);

        $this->withHeaders(['X-Country' => 'US'])->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();

        $this->withHeaders(['X-Country' => 'DE', 'X-Locale' => 'ru'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);
    }

    public function test_update_saves_translations_and_countries(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        Sanctum::actingAs($developer);

        $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Новое RU',
            'description' => 'Описание RU',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'translations' => [
                'ru' => ['title' => 'Новое RU', 'description' => 'Описание RU'],
                'fr' => ['title' => 'Titre FR', 'description' => 'Description FR'],
                'it' => ['title' => 'Titolo IT', 'description' => 'Descrizione IT'],
            ],
            'countries' => ['FR', 'IT'],
        ])->assertOk();

        $watchface->refresh();
        $this->assertSame('Titolo IT', $watchface->title);
        $this->assertSame('Titre FR', $watchface->translations()->where('locale', 'fr')->value('title'));
        $this->assertSame('Titolo IT', $watchface->translations()->where('locale', 'it')->value('title'));
        $this->assertFalse($watchface->translations()->where('locale', 'en')->exists());
        $this->assertEqualsCanonicalizing(['FR', 'IT'], $watchface->countries()->pluck('country_code')->all());
    }

    public function test_germany_requires_german_translation(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer, ['status' => 'draft']);
        Sanctum::actingAs($developer);

        $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Русское название',
            'description' => 'Русское описание',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'translations' => [
                'ru' => ['title' => 'Русское название', 'description' => 'Русское описание'],
            ],
            'countries' => ['DE'],
        ])->assertStatus(422);

        $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Deutscher Titel',
            'description' => 'Deutsche Beschreibung',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'translations' => [
                'de' => ['title' => 'Deutscher Titel', 'description' => 'Deutsche Beschreibung'],
            ],
            'countries' => ['DE'],
        ])->assertOk();
    }

    public function test_other_countries_token_is_visible_outside_named_markets(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        $watchface->countries()->create(['country_code' => WatchfaceLocale::OTHER_COUNTRY]);

        $this->withHeaders(['X-Country' => 'BR'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();
    }

    public function test_required_locales_follow_selected_markets(): void
    {
        $this->assertSame(['ru'], WatchfaceLocale::requiredLocalesForCountries(['RU']));
        $this->assertSame(['ru'], WatchfaceLocale::requiredLocalesForCountries(['RU', 'KZ']));
        $this->assertSame(['de'], WatchfaceLocale::requiredLocalesForCountries(['DE']));
        $this->assertSame(['en'], WatchfaceLocale::requiredLocalesForCountries(['US', 'GB']));
        $this->assertSame(['en', 'it', 'fr'], WatchfaceLocale::requiredLocalesForCountries(['IT', 'FR', 'XO']));
        $this->assertSame(WatchfaceLocale::SUPPORTED, WatchfaceLocale::requiredLocalesForCountries([]));
        $this->assertSame('en', WatchfaceLocale::defaultLocaleForCountry('BR'));
        $this->assertSame('en', WatchfaceLocale::defaultLocaleForCountry('PL'));
        $this->assertSame('de', WatchfaceLocale::defaultLocaleForCountry('DE'));
        $this->assertSame('ru', WatchfaceLocale::defaultLocaleForCountry('KZ'));
        $this->assertSame('ru', WatchfaceLocale::defaultLocaleForCountry('RU'));
    }

    public function test_unknown_country_uses_cis_catalog(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        $watchface->countries()->create(['country_code' => WatchfaceLocale::DEFAULT_COUNTRY]);

        $this->assertTrue(WatchfaceLocale::isVisibleInCountry($watchface, null));
        $ids = WatchfaceLocale::scopeVisibleInCountry(Watchface::query(), null)->pluck('id');
        $this->assertTrue($ids->contains($watchface->id));

        $this->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);
    }

    public function test_cis_market_is_visible_across_cis_and_hidden_outside(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        $watchface->countries()->create(['country_code' => WatchfaceLocale::DEFAULT_COUNTRY]);

        $this->withHeaders(['X-Country' => 'RU'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug)
            ->assertJsonPath('currency', 'RUB');

        $this->withHeaders(['X-Country' => 'KZ'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug)
            ->assertJsonPath('currency', 'RUB');

        $this->withHeaders(['X-Country' => 'KZ', 'X-Locale' => 'ru'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('title', 'Русское название');

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();
    }

    public function test_device_region_country_hides_watchface_outside_selected_markets(): void
    {
        $developer = $this->developer();
        $watchface = $this->createWatchface($developer);
        $watchface->countries()->create(['country_code' => WatchfaceLocale::DEFAULT_COUNTRY]);

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();

        $this->withHeaders(['X-Country' => 'DE'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();

        $this->withHeaders(['X-Country' => 'RU'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);

        $this->withHeaders(['X-Country' => 'RU', 'CF-IPCountry' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);

        $this->withHeaders(['X-Country' => 'US', 'CF-IPCountry' => 'RU'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertNotFound();

        $watchface->countries()->create(['country_code' => 'US']);
        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('slug', $watchface->slug);
    }

    public function test_create_defaults_countries_to_cis(): void
    {
        $developer = $this->developer();
        $watchface = app(WatchfaceService::class)->create([
            'title' => 'Новый циферблат',
            'description' => 'Описание',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
        ], $developer->id);

        $this->assertEqualsCanonicalizing(
            WatchfaceLocale::CIS_COUNTRIES,
            $watchface->countries()->pluck('country_code')->all()
        );
    }

    public function test_same_screenshot_can_be_attached_to_each_locale(): void
    {
        $developer = $this->developer();
        Sanctum::actingAs($developer);
        $watchface = $this->createWatchface($developer);
        $upload = Upload::create([
            'filename' => 'shared-shot.png',
            'original_name' => 'shared-shot.png',
            'mime' => 'image/png',
            'size' => 120,
            'user_id' => $developer->id,
        ]);

        $this->postJson("/api/dev/watchfaces/{$watchface->id}/files", [
            'files' => [
                ['upload_id' => $upload->id, 'type' => 'screenshot', 'sort_order' => 0, 'locale' => 'ru'],
                ['upload_id' => $upload->id, 'type' => 'screenshot', 'sort_order' => 0, 'locale' => 'en'],
            ],
        ])->assertOk();

        $this->assertSame(2, WatchfaceFile::where('watchface_id', $watchface->id)->where('type', 'screenshot')->count());

        $this->postJson("/api/dev/watchfaces/{$watchface->id}/files", [
            'files' => [
                ['upload_id' => $upload->id, 'type' => 'screenshot', 'sort_order' => 1, 'locale' => 'ru'],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('watchface_files', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'locale' => 'en',
            'sort_order' => 0,
        ]);
        $this->assertDatabaseHas('watchface_files', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'locale' => 'ru',
            'sort_order' => 1,
        ]);
    }

    public function test_locale_helper_normalizes_headers(): void
    {
        $this->assertSame('de', WatchfaceLocale::normalizeLocale('de-DE,de;q=0.9'));
        $this->assertSame('US', WatchfaceLocale::normalizeCountry('us'));
        $this->assertNull(WatchfaceLocale::normalizeCountry('XX'));
    }
}
