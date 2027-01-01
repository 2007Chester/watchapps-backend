<?php

namespace Tests\Unit;

use App\Services\PushNotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushNotificationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('fcm_v1_access_token');
    }

    public function test_send_png_includes_notification_image_and_data(): void
    {
        Cache::put('fcm_v1_access_token', 'test-token', 3600);

        putenv('FIREBASE_PROJECT_ID=watch-apps-test');
        $_ENV['FIREBASE_PROJECT_ID'] = 'watch-apps-test';

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/*' => Http::response(['name' => 'projects/test/messages/1'], 200),
        ]);

        $imageUrl = 'https://watchapps.ru/storage/uploads/icon-test.png';
        $service = app(PushNotificationService::class);
        $service->send(
            ['device-token-1'],
            'Test title',
            'Test body',
            $imageUrl,
            ['type' => 'new_watchface', 'watchface_id' => '42', 'slug' => 'test-slug']
        );

        Http::assertSent(function ($request) use ($imageUrl) {
            if (! str_contains($request->url(), 'fcm.googleapis.com')) {
                return false;
            }

            $body = $request->data();
            $message = $body['message'] ?? [];

            return ($message['notification']['title'] ?? null) === 'Test title'
                && ($message['notification']['body'] ?? null) === 'Test body'
                && ($message['notification']['image'] ?? null) === $imageUrl
                && ($message['android']['notification']['image'] ?? null) === $imageUrl
                && ($message['android']['notification']['channel_id'] ?? null) === 'watchapps_notifications'
                && ($message['data']['title'] ?? null) === 'Test title'
                && ($message['data']['body'] ?? null) === 'Test body'
                && ($message['data']['image'] ?? null) === $imageUrl
                && ($message['data']['type'] ?? null) === 'new_watchface'
                && ($message['android']['priority'] ?? null) === 'HIGH';
        });
    }

    public function test_send_webp_stays_data_only_without_notification_image(): void
    {
        Cache::put('fcm_v1_access_token', 'test-token', 3600);

        putenv('FIREBASE_PROJECT_ID=watch-apps-test');
        $_ENV['FIREBASE_PROJECT_ID'] = 'watch-apps-test';

        Http::fake([
            'https://fcm.googleapis.com/v1/projects/*' => Http::response(['name' => 'projects/test/messages/1'], 200),
        ]);

        $imageUrl = 'https://watchapps.ru/storage/uploads/icon-test.webp';
        $service = app(PushNotificationService::class);
        $service->send(
            ['device-token-1'],
            'Test title',
            'Test body',
            $imageUrl,
            ['type' => 'new_watchface']
        );

        Http::assertSent(function ($request) use ($imageUrl) {
            if (! str_contains($request->url(), 'fcm.googleapis.com')) {
                return false;
            }

            $body = $request->data();
            $message = $body['message'] ?? [];

            return ! isset($message['notification'])
                && ! isset($message['android']['notification'])
                && ($message['data']['image'] ?? null) === $imageUrl
                && ($message['android']['priority'] ?? null) === 'HIGH';
        });
    }
}
