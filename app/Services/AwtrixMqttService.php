<?php

namespace App\Services;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

class AwtrixMqttService
{
    public function publish(string $username, string $password, string $prefix, string $text): array
    {
        $normalized = $this->normalizePrefix($prefix);
        if ($normalized['error'] !== null) {
            return [
                'success' => false,
                'message' => $normalized['error'],
            ];
        }

        $broker = (string) config('awtrix_mqtt.broker');
        $port = (int) config('awtrix_mqtt.port');
        $useTls = (bool) config('awtrix_mqtt.tls');
        $verifyTls = (bool) config('awtrix_mqtt.tls_verify');
        $clientId = (string) config('awtrix_mqtt.client_id_prefix').bin2hex(random_bytes(4));

        $topic = $normalized['prefix'].'/notify';
        $payload = json_encode(['text' => $text], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            return [
                'success' => false,
                'message' => 'Не удалось сформировать JSON для AWTRIX.',
            ];
        }

        try {
            $settings = (new ConnectionSettings)
                ->setUsername($username)
                ->setPassword($password);

            if (method_exists($settings, 'setUseTls')) {
                $settings = $settings->setUseTls($useTls);
            }
            if (method_exists($settings, 'setTlsVerifyPeer')) {
                $settings = $settings->setTlsVerifyPeer($verifyTls);
            }
            if (method_exists($settings, 'setTlsVerifyPeerName')) {
                $settings = $settings->setTlsVerifyPeerName($verifyTls);
            }
            if (method_exists($settings, 'setTlsSelfSignedAllowed')) {
                $settings = $settings->setTlsSelfSignedAllowed(! $verifyTls);
            }
            if (method_exists($settings, 'setConnectTimeout')) {
                $settings = $settings->setConnectTimeout(3);
            }
            if (method_exists($settings, 'setSocketTimeout')) {
                $settings = $settings->setSocketTimeout(3);
            }

            $client = new MqttClient($broker, $port, $clientId);
            $client->connect($settings, true);
            $client->publish($topic, $payload, 1, true);
            $client->disconnect();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Ошибка MQTT: '.$e->getMessage(),
            ];
        }

        return [
            'success' => true,
        ];
    }

    public function normalizePrefix(string $prefix): array
    {
        $trimmed = trim($prefix);
        if ($trimmed === '') {
            return [
                'prefix' => null,
                'error' => 'Префикс MQTT пустой.',
            ];
        }

        if (str_contains($trimmed, '/')) {
            return [
                'prefix' => null,
                'error' => 'Префикс MQTT не должен содержать слеши.',
            ];
        }

        if (! preg_match('/^[a-z0-9_-]{1,64}$/', $trimmed)) {
            return [
                'prefix' => null,
                'error' => 'Префикс MQTT должен содержать только латиницу, цифры, _ или -.',
            ];
        }

        return [
            'prefix' => $trimmed,
            'error' => null,
        ];
    }
}
