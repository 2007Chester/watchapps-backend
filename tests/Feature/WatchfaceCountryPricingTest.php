<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Services\ExchangeRateService;
use App\Support\WatchfacePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WatchfaceCountryPricingTest extends TestCase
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

    private function createPaidWatchface(User $developer, array $overrides = []): Watchface
    {
        $price = (int) ($overrides['price'] ?? 199);

        return Watchface::create(array_merge([
            'developer_id' => $developer->id,
            'title' => 'Paid face',
            'slug' => 'paid-face-'.uniqid(),
            'description' => 'Desc',
            'price' => $price,
            'price_currency' => 'RUB',
            'price_input' => $price,
            'price_usd' => 2.21,
            'price_eur' => 2.03,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ], $overrides));
    }

    public function test_catalog_returns_converted_currency_for_country(): void
    {
        $developer = $this->developer();
        $watchface = $this->createPaidWatchface($developer);

        $this->withHeaders(['X-Country' => 'DE'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('price', 2.03)
            ->assertJsonPath('currency', 'EUR');

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('price', 2.21)
            ->assertJsonPath('currency', 'USD');

        $this->withHeaders(['X-Country' => 'RU'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('price', 199)
            ->assertJsonPath('currency', 'RUB');
    }

    public function test_discount_percent_applies_to_local_currency(): void
    {
        $developer = $this->developer();
        $watchface = $this->createPaidWatchface($developer, [
            'price' => 360,
            'price_input' => 360,
            'price_usd' => 4.00,
            'price_eur' => 3.67,
            'discount_percent' => 50,
            'discount_price' => 180,
            'discount_start_at' => now('Europe/Moscow')->subDay(),
            'discount_end_at' => now('Europe/Moscow')->addDay(),
        ]);

        $this->withHeaders(['X-Country' => 'US'])
            ->getJson("/api/watchface/{$watchface->slug}")
            ->assertOk()
            ->assertJsonPath('price', 4)
            ->assertJsonPath('discount_price', 2)
            ->assertJsonPath('currency', 'USD');
    }

    public function test_update_converts_input_currency_to_store_prices(): void
    {
        $developer = $this->developer();
        $watchface = $this->createPaidWatchface($developer, ['status' => 'draft']);
        Sanctum::actingAs($developer);

        $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Paid face',
            'description' => 'Desc',
            'price' => 2.99,
            'price_currency' => 'EUR',
            'is_free' => false,
            'type' => 'watchface',
            'countries' => ['DE', 'FR'],
            'translations' => [
                'de' => ['title' => 'DE title', 'description' => 'DE desc'],
                'fr' => ['title' => 'FR title', 'description' => 'FR desc'],
            ],
        ])->assertOk();

        $watchface->refresh();
        $this->assertEqualsCanonicalizing(['DE', 'FR'], $watchface->countries()->pluck('country_code')->all());
        $this->assertSame('EUR', $watchface->price_currency);
        $this->assertSame(2.99, (float) $watchface->price_input);
        $this->assertSame(293, (int) $watchface->price);
        $this->assertSame(2.99, (float) $watchface->price_eur);
        $this->assertSame(3.26, (float) $watchface->price_usd);
        $this->assertSame(0, $watchface->prices()->count());
    }

    public function test_usd_price_below_minimum_is_rejected(): void
    {
        $developer = $this->developer();
        $watchface = $this->createPaidWatchface($developer, ['status' => 'draft']);
        Sanctum::actingAs($developer);

        $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Paid face',
            'description' => 'Desc',
            'price' => 0.5,
            'price_currency' => 'USD',
            'is_free' => false,
            'type' => 'watchface',
        ])->assertStatus(422);
    }

    public function test_purchase_is_blocked_outside_sale_countries(): void
    {
        $developer = $this->developer();
        $watchface = $this->createPaidWatchface($developer);
        $watchface->countries()->create(['country_code' => 'DE']);
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->withHeaders(['X-Country' => 'US'])
            ->postJson('/api/purchase', ['watchface_id' => $watchface->id])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_pricing_helper_maps_country_to_store_currency(): void
    {
        $this->assertSame('EUR', WatchfacePricing::currencyForCountry('DE'));
        $this->assertSame('EUR', WatchfacePricing::currencyForCountry('GB'));
        $this->assertSame('USD', WatchfacePricing::currencyForCountry('US'));
        $this->assertSame('USD', WatchfacePricing::currencyForCountry('BR'));
        $this->assertSame('USD', WatchfacePricing::currencyForCountry('PL'));
        $this->assertSame('RUB', WatchfacePricing::currencyForCountry('KZ'));
        $this->assertSame('RUB', WatchfacePricing::currencyForCountry(null));
        $this->assertSame(978, (int) WatchfacePricing::numericCode('EUR'));
        $this->assertSame(299, WatchfacePricing::toMinorUnits(2.99, 'EUR'));
    }

    public function test_exchange_rates_endpoint_returns_usd_and_eur(): void
    {
        Sanctum::actingAs($this->developer());

        $this->getJson('/api/dev/exchange-rates')
            ->assertOk()
            ->assertJsonPath('base', 'RUB')
            ->assertJsonPath('rates.USD', 90)
            ->assertJsonPath('rates.EUR', 98);
    }

    public function test_cbr_payload_is_parsed(): void
    {
        $parsed = app(ExchangeRateService::class)->parseCbrPayload([
            'Valute' => [
                'USD' => ['Value' => 91.5, 'Nominal' => 1],
                'EUR' => ['Value' => 197.0, 'Nominal' => 2],
            ],
        ]);

        $this->assertSame(91.5, $parsed['USD']);
        $this->assertSame(98.5, $parsed['EUR']);
    }
}
