<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class AwtrixMqttCredentialsService
{
    private string $passwordFile = '/var/lib/mosquitto/passwd';

    public function upsert(string $username, string $password): array
    {
        if ($username === '' || $password === '') {
            return [
                'success' => false,
                'message' => 'MQTT логин или пароль пустые.',
            ];
        }

        $command = ['mosquitto_passwd', '-b'];
        if (! file_exists($this->passwordFile)) {
            $command[] = '-c';
        }
        $command[] = $this->passwordFile;
        $command[] = $username;
        $command[] = $password;

        $process = new Process($command);
        $process->setTimeout(5);
        $process->run();

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput() ?: $process->getOutput());

            return [
                'success' => false,
                'message' => $error !== '' ? $error : 'Не удалось обновить пароль MQTT.',
            ];
        }

        $reloadResult = $this->reloadBroker();
        if (! $reloadResult['success']) {
            return $reloadResult;
        }

        return [
            'success' => true,
        ];
    }

    private function reloadBroker(): array
    {
        $reload = new Process(['sudo', '/bin/systemctl', 'reload', 'mosquitto']);
        $reload->setTimeout(5);
        $reload->run();

        if ($reload->isSuccessful()) {
            return ['success' => true];
        }

        $restart = new Process(['sudo', '/bin/systemctl', 'restart', 'mosquitto']);
        $restart->setTimeout(10);
        $restart->run();

        if ($restart->isSuccessful()) {
            return ['success' => true];
        }

        $error = trim($restart->getErrorOutput() ?: $restart->getOutput());

        return [
            'success' => false,
            'message' => $error !== '' ? $error : 'Не удалось перезапустить MQTT брокер.',
        ];
    }
}
