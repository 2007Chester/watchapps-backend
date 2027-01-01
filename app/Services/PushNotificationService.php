<?php

namespace App\Services;

use App\Models\UserDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PushNotificationService
{
    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_CACHE_KEY = 'fcm_v1_access_token';

    private const TOKEN_TTL_SECONDS = 50 * 60; // 50 минут

    /** Должен совпадать с CHANNEL_ID в WatchAppsMessagingService. */
    private const ANDROID_NOTIFICATION_CHANNEL = 'watchapps_notifications';

    private ?string $cachedProjectId = null;

    /**
     * @param  array<string>  $tokens
     */
    public function send(
        array $tokens,
        string $title,
        string $body,
        ?string $imageUrl = null,
        array $data = [],
        bool $requireImage = false
    ): void {
        $tokens = array_values(array_filter(array_unique($tokens)));
        if (empty($tokens)) {
            return;
        }

        $imageUrl = $imageUrl !== null ? trim($imageUrl) : null;
        if ($imageUrl === '') {
            $imageUrl = null;
        }

        if ($requireImage && empty($imageUrl)) {
            Log::warning('PushNotificationService: push skipped — image is required', [
                'title' => $title,
                'type' => $data['type'] ?? null,
                'tokens_count' => count($tokens),
            ]);

            return;
        }

        if (empty($imageUrl) && in_array($data['type'] ?? '', [
            'weekly_best_watchface',
            'monthly_best_watchface',
            'editor_choice_watchface',
        ], true)) {
            Log::warning('PushNotificationService: marketing push without image skipped', [
                'type' => $data['type'],
                'tokens_count' => count($tokens),
            ]);

            return;
        }

        $projectId = env('FIREBASE_PROJECT_ID') ?: ($this->readProjectIdFromCredentials() ?: null);
        $accessToken = $this->getAccessToken();

        if (empty($projectId) || empty($accessToken)) {
            Log::warning('PushNotificationService: project_id or access token missing');

            return;
        }

        // data всегда: приложение в foreground рисует BigPictureStyle из data.image.
        // Для JPEG/PNG дополнительно notification.image — в фоне система сама показывает картинку
        // (data-only часто теряет изображение: сервис убивают до конца загрузки Coil).
        // WebP оставляем только в data — FCM/система его часто не отображает.
        $dataPayload = [];
        foreach (array_merge(['title' => $title, 'body' => $body], $data) as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $dataPayload[$key] = (string) $value;
        }
        if (! empty($imageUrl)) {
            $dataPayload['image'] = $imageUrl;
        }

        $useSystemNotificationImage = $this->isFcmDisplayableImageUrl($imageUrl);

        foreach ($tokens as $token) {
            $message = [
                'token' => $token,
                'data' => $dataPayload,
                'android' => [
                    'priority' => 'HIGH',
                ],
            ];

            if ($useSystemNotificationImage && ! empty($imageUrl)) {
                $message['notification'] = [
                    'title' => $title,
                    'body' => $body,
                    'image' => $imageUrl,
                ];
                $message['android']['notification'] = [
                    'channel_id' => self::ANDROID_NOTIFICATION_CHANNEL,
                    'image' => $imageUrl,
                    'notification_priority' => 'PRIORITY_HIGH',
                ];
            }

            $payload = ['message' => $message];

            try {
                $response = Http::withToken($accessToken)
                    ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", $payload);

                if ($response->failed()) {
                    Log::error('PushNotificationService: FCM v1 request failed', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                        'token' => $token,
                        'image_url' => $imageUrl,
                    ]);
                    if ($response->status() === 404 && str_contains($response->body(), 'UNREGISTERED')) {
                        UserDevice::where('push_token', $token)->update(['push_token' => null]);
                    }
                } else {
                    Log::info('PushNotificationService: FCM v1 sent', [
                        'token' => $token,
                        'status' => $response->status(),
                        'image_url' => $imageUrl,
                        'response' => $response->json(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('PushNotificationService: exception', [
                    'error' => $e->getMessage(),
                    'token' => $token,
                ]);
            }
        }
    }

    /**
     * JPEG/PNG/BMP FCM умеет показывать в system tray; WebP — нет (оставляем data-only).
     */
    private function isFcmDisplayableImageUrl(?string $url): bool
    {
        if ($url === null || trim($url) === '') {
            return false;
        }

        $path = parse_url(trim($url), PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return false;
        }

        $ext = strtolower(pathinfo(rawurldecode($path), PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'bmp'], true);
    }

    private function getAccessToken(): ?string
    {
        return Cache::remember(self::TOKEN_CACHE_KEY, self::TOKEN_TTL_SECONDS, function () {
            $credentialsPath = env('FIREBASE_CREDENTIALS_PATH') ?: base_path('storage/credentials/firebase-service-account.json');

            if (empty($credentialsPath) || ! File::exists($credentialsPath)) {
                Log::warning('PushNotificationService: credentials file not found', [
                    'path' => $credentialsPath,
                ]);

                return null;
            }

            $content = File::get($credentialsPath);
            $creds = json_decode($content, true);
            if (! is_array($creds)) {
                Log::warning('PushNotificationService: invalid credentials file');

                return null;
            }

            $clientEmail = $creds['client_email'] ?? null;
            $privateKey = $creds['private_key'] ?? null;
            $tokenUri = $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';

            if (empty($clientEmail) || empty($privateKey)) {
                Log::warning('PushNotificationService: missing client_email or private_key');

                return null;
            }

            $now = time();
            $jwtHeader = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $jwtClaimSet = $this->base64UrlEncode(json_encode([
                'iss' => $clientEmail,
                'scope' => self::FCM_SCOPE,
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $unsignedJwt = $jwtHeader.'.'.$jwtClaimSet;
            $signature = '';
            $signed = openssl_sign($unsignedJwt, $signature, $privateKey, 'sha256');

            if (! $signed) {
                Log::warning('PushNotificationService: failed to sign JWT');

                return null;
            }

            $jwt = $unsignedJwt.'.'.$this->base64UrlEncode($signature);

            try {
                $response = Http::asForm()->post($tokenUri, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

                if ($response->failed()) {
                    Log::error('PushNotificationService: failed to fetch access token', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);

                    return null;
                }

                $token = $response->json('access_token');
                if (! $token) {
                    Log::error('PushNotificationService: access_token missing in response', [
                        'response' => $response->json(),
                    ]);

                    return null;
                }

                return $token;
            } catch (\Throwable $e) {
                Log::error('PushNotificationService: exception while fetching token', [
                    'error' => $e->getMessage(),
                ]);

                return null;
            }
        });
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function readProjectIdFromCredentials(): ?string
    {
        if ($this->cachedProjectId !== null) {
            return $this->cachedProjectId;
        }

        $credentialsPath = env('FIREBASE_CREDENTIALS_PATH') ?: base_path('storage/credentials/firebase-service-account.json');
        if (empty($credentialsPath) || ! File::exists($credentialsPath)) {
            return null;
        }

        $content = File::get($credentialsPath);
        $creds = json_decode($content, true);
        $this->cachedProjectId = is_array($creds) ? ($creds['project_id'] ?? null) : null;

        return $this->cachedProjectId;
    }
}
