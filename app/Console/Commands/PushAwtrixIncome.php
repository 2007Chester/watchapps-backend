<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AwtrixMqttService;
use App\Services\DeveloperIncomeDisplayService;
use Illuminate\Console\Command;

class PushAwtrixIncome extends Command
{
    protected $signature = 'watchapps:push-awtrix-income';

    protected $description = 'Push developer income to AWTRIX devices';

    public function handle(AwtrixMqttService $mqttService, DeveloperIncomeDisplayService $incomeService): int
    {
        $baseQuery = User::where('awtrix_mqtt_enabled', true)
            ->whereNotNull('awtrix_mqtt_username')
            ->whereNotNull('awtrix_mqtt_prefix')
            ->whereNotNull('awtrix_mqtt_password')
            ->whereHas('roles', function ($query) {
                $query->where('role', 'developer');
            });

        $count = (clone $baseQuery)->count();
        $this->info('AWTRIX MQTT push: found developers='.$count);

        $baseQuery->chunkById(100, function ($developers) use ($mqttService, $incomeService) {
            foreach ($developers as $developer) {
                $payload = $incomeService->buildForDeveloper($developer->id);
                $text = $payload['display']['text'];

                $result = $mqttService->publish(
                    $developer->awtrix_mqtt_username,
                    $developer->awtrix_mqtt_password,
                    $developer->awtrix_mqtt_prefix,
                    $text
                );

                if ($result['success']) {
                    $developer->awtrix_mqtt_last_pushed_at = now();
                    $developer->awtrix_mqtt_last_error = null;
                    $developer->save();
                    $this->info('AWTRIX MQTT push OK for developer_id='.$developer->id);
                } else {
                    $developer->awtrix_mqtt_last_error = $this->normalizeError($result['message'] ?? null);
                    $developer->save();
                    $this->error('AWTRIX MQTT push failed for developer_id='.$developer->id.': '.($result['message'] ?? 'unknown'));
                }

                usleep(100000);
            }
        });

        return Command::SUCCESS;
    }

    private function normalizeError(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        $trimmed = trim($message);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, 512);
    }
}
