<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use App\Services\RestoreStubService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class RestoreSalesFromTinkoffReport extends Command
{
    protected $signature = 'watchapps:restore-sales-from-tinkoff-report
                            {path : Путь к XLS-отчёту Тинькофф}
                            {--from=2026-07-12 : Начало периода (Y-m-d)}
                            {--to=2026-07-15 : Конец периода (Y-m-d)}
                            {--apply : Записать изменения в БД (по умолчанию dry-run)}
                            {--create-missing-stubs : Создать заглушки users/watchfaces для отсутствующих FK}';

    protected $description = 'Восстановить watchface_sales из отчёта эквайринга Тинькофф';

    /** @var array<int, float> */
    private array $watchfaceCashPrices = [];

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path)) {
            $this->error("Файл не найден: {$path}");

            return self::FAILURE;
        }

        try {
            $from = Carbon::parse((string) $this->option('from'))->startOfDay();
            $to = Carbon::parse((string) $this->option('to'))->endOfDay();
        } catch (\Throwable) {
            $this->error('Неверный формат --from/--to. Пример: 2026-07-12');

            return self::FAILURE;
        }

        $orders = $this->parseReport($path, $from, $to);
        if ($orders === null) {
            return self::FAILURE;
        }

        if ($orders === []) {
            $this->warn('В отчёте нет подтверждённых операций за указанный период.');

            return self::SUCCESS;
        }

        $this->watchfaceCashPrices = $this->buildWatchfaceCashPrices($orders);

        $apply = (bool) $this->option('apply');
        $createStubs = (bool) $this->option('create-missing-stubs');
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = 0;
        $stubUsers = 0;
        $stubWatchfaces = 0;

        $this->info(sprintf(
            'Найдено подтверждённых операций: %d (%s — %s)',
            count($orders),
            $from->toDateString(),
            $to->toDateString()
        ));

        if ($createStubs) {
            $this->comment('Режим заглушек: отсутствующие users/watchfaces будут созданы как служебные записи (не в витрине).');
        }

        foreach ($orders as $row) {
            $result = $this->processOrder($row, $apply, $createStubs, $stubUsers, $stubWatchfaces);
            match ($result) {
                'created' => $created++,
                'updated' => $updated++,
                'skipped' => $skipped++,
                default => $errors++,
            };

            if ($result === 'error') {
                $this->warn("Ошибка: {$row['order_id']} — {$row['error']}");
            }
        }

        $this->newLine();
        $this->info($apply ? 'Применено:' : 'Dry-run (без записи в БД):');
        $this->line("  создано: {$created}");
        $this->line("  обновлено: {$updated}");
        $this->line("  без изменений: {$skipped}");
        $this->line("  ошибок: {$errors}");
        if ($createStubs) {
            $this->line('  заглушек users: '.$stubUsers);
            $this->line('  заглушек watchfaces: '.$stubWatchfaces);
        }

        if (! $apply && ($created > 0 || $updated > 0)) {
            $this->comment('Для записи в БД запустите с флагом --apply');
        }

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, array{order_id:string,paid_at:string,amount:float}>  $orders
     * @return array<int, float>
     */
    private function buildWatchfaceCashPrices(array $orders): array
    {
        $prices = [];

        foreach ($orders as $row) {
            $parsed = $this->parseOrderId($row['order_id']);
            if ($parsed === null) {
                continue;
            }

            $watchfaceId = $parsed['watchface_id'];
            $prices[$watchfaceId] = max($prices[$watchfaceId] ?? 0.0, (float) $row['amount']);
        }

        return $prices;
    }

    /**
     * @return array<int, array{order_id:string,paid_at:string,amount:float}>|null
     */
    private function parseReport(string $path, Carbon $from, Carbon $to): ?array
    {
        $script = <<<'PY'
import json, sys, xlrd
from datetime import datetime
path, from_s, to_s = sys.argv[1], sys.argv[2], sys.argv[3]
from_dt = datetime.strptime(from_s + ' 00:00:00', '%Y-%m-%d %H:%M:%S')
to_dt = datetime.strptime(to_s + ' 23:59:59', '%Y-%m-%d %H:%M:%S')
wb = xlrd.open_workbook(path)
sh = wb.sheet_by_index(0)
out = []
for r in range(1, sh.nrows):
    oid = str(sh.cell_value(r, 0)).strip()
    dt = str(sh.cell_value(r, 1)).strip()
    amount = float(sh.cell_value(r, 3))
    status = str(sh.cell_value(r, 4)).strip()
    if status != 'Confirmed' or not oid.startswith('wf-'):
        continue
    paid = datetime.strptime(dt, '%d.%m.%Y %H:%M')
    if paid < from_dt or paid > to_dt:
        continue
    out.append({
        'order_id': oid,
        'paid_at': paid.strftime('%Y-%m-%d %H:%M:%S'),
        'amount': amount,
    })
print(json.dumps(out, ensure_ascii=False))
PY;

        $result = Process::run([
            'python3',
            '-c',
            $script,
            $path,
            $from->toDateString(),
            $to->toDateString(),
        ]);

        if (! $result->successful()) {
            $this->error('Не удалось разобрать XLS: '.trim($result->errorOutput() ?: $result->output()));

            return null;
        }

        $decoded = json_decode(trim($result->output()), true);
        if (! is_array($decoded)) {
            $this->error('Некорректный JSON после разбора отчёта.');

            return null;
        }

        return $decoded;
    }

    /**
     * @param  array{order_id:string,paid_at:string,amount:float,error?:string}  $row
     */
    private function processOrder(
        array &$row,
        bool $apply,
        bool $createStubs,
        int &$stubUsers,
        int &$stubWatchfaces
    ): string {
        $parsed = $this->parseOrderId($row['order_id']);
        if ($parsed === null) {
            $row['error'] = 'некорректный order_id';

            return 'error';
        }

        $watchface = Watchface::query()->find($parsed['watchface_id']);
        if (! $watchface && $createStubs) {
            $watchface = $this->ensureStubWatchface($parsed['watchface_id'], $apply, $stubWatchfaces);
        }
        if (! $watchface) {
            $row['error'] = "циферблат #{$parsed['watchface_id']} не найден";

            return 'error';
        }

        if (! User::query()->whereKey($parsed['user_id'])->exists()) {
            if ($createStubs) {
                $created = $this->ensureStubUser($parsed['user_id'], $apply, $stubUsers);
                if (! $created) {
                    $row['error'] = "не удалось создать заглушку пользователя #{$parsed['user_id']}";

                    return 'error';
                }
            } else {
                $row['error'] = "пользователь #{$parsed['user_id']} не найден";

                return 'error';
            }
        }

        $paidAt = Carbon::parse($row['paid_at'], 'Europe/Moscow');
        $cashAmount = round((float) $row['amount'], 2);
        $watchfacePrice = $this->resolveWatchfacePrice($watchface);
        $bonusSpent = max(0, (int) round($watchfacePrice - $cashAmount));
        [$developerRevenue, $platformRevenue, $feePercent] = WatchfaceSale::calculateRevenueParts($cashAmount);

        $existing = WatchfaceSale::query()->where('order_id', $row['order_id'])->first();
        if ($existing) {
            $needsUpdate = abs((float) $existing->price - $cashAmount) > 0.009
                || optional($existing->created_at)?->format('Y-m-d H:i:s') !== $paidAt->format('Y-m-d H:i:s')
                || optional($existing->confirmed_at)?->format('Y-m-d H:i:s') !== $paidAt->format('Y-m-d H:i:s')
                || $existing->restored_at === null;

            if (! $needsUpdate) {
                return 'skipped';
            }

            if ($apply) {
                $existing->forceFill([
                    'watchface_id' => $parsed['watchface_id'],
                    'user_id' => $parsed['user_id'],
                    'developer_id' => $watchface->developer_id,
                    'price' => $cashAmount,
                    'currency' => 'RUB',
                    'bonus_spent_points' => $bonusSpent > 0 ? $bonusSpent : null,
                    'developer_revenue' => $developerRevenue,
                    'platform_revenue' => $platformRevenue,
                    'platform_fee_percent' => $feePercent,
                    'confirmed_at' => $paidAt,
                    'restored_at' => now(),
                ]);
                $existing->created_at = $paidAt;
                $existing->updated_at = $paidAt;
                $existing->save();
            }

            return 'updated';
        }

        if ($apply) {
            DB::transaction(function () use (
                $row,
                $parsed,
                $watchface,
                $paidAt,
                $cashAmount,
                $bonusSpent,
                $developerRevenue,
                $platformRevenue,
                $feePercent
            ) {
                $sale = new WatchfaceSale([
                    'order_id' => $row['order_id'],
                    'watchface_id' => $parsed['watchface_id'],
                    'user_id' => $parsed['user_id'],
                    'developer_id' => $watchface->developer_id,
                    'price' => $cashAmount,
                    'currency' => 'RUB',
                    'bonus_spent_points' => $bonusSpent > 0 ? $bonusSpent : null,
                    'developer_revenue' => $developerRevenue,
                    'platform_revenue' => $platformRevenue,
                    'platform_fee_percent' => $feePercent,
                    'confirmed_at' => $paidAt,
                    'restored_at' => now(),
                ]);
                $sale->created_at = $paidAt;
                $sale->updated_at = $paidAt;
                $sale->save();
            });
        }

        return 'created';
    }

    private function ensureStubUser(int $userId, bool $apply, int &$stubUsers): bool
    {
        if (User::query()->whereKey($userId)->exists()) {
            return true;
        }

        if (! $apply) {
            $stubUsers++;

            return true;
        }

        $now = now();
        $email = "restored-user-{$userId}@internal.watchapps";

        DB::table('users')->insert([
            'id' => $userId,
            'name' => "Восстановленный покупатель #{$userId}",
            'email' => $email,
            'password' => Hash::make(Str::password(32)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        UserRole::query()->firstOrCreate([
            'user_id' => $userId,
            'role' => 'user',
        ]);

        $this->syncAutoIncrement('users', $userId);
        $stubUsers++;
        $this->line("  + заглушка user #{$userId} ({$email})");

        return true;
    }

    private function ensureStubWatchface(int $watchfaceId, bool $apply, int &$stubWatchfaces): ?Watchface
    {
        $existing = Watchface::query()->find($watchfaceId);
        if ($existing) {
            return $existing;
        }

        if (! $apply) {
            $stubWatchfaces++;

            return new Watchface([
                'id' => $watchfaceId,
                'developer_id' => $this->resolveStubWatchfaceDeveloperId($watchfaceId),
                'title' => "Восстановленный циферблат #{$watchfaceId}",
                'slug' => "restored-wf-{$watchfaceId}",
                'price' => (int) round($this->watchfaceCashPrices[$watchfaceId] ?? 0),
                'is_free' => false,
                'type' => 'watchface',
                'status' => 'draft',
            ]);
        }

        $developerId = $this->resolveStubWatchfaceDeveloperId($watchfaceId);
        if ($developerId === null) {
            return null;
        }

        $now = now();
        $price = (int) max(0, round($this->watchfaceCashPrices[$watchfaceId] ?? 0));

        DB::table('watchfaces')->insert([
            'id' => $watchfaceId,
            'developer_id' => $developerId,
            'title' => "Восстановленный циферблат #{$watchfaceId}",
            'slug' => "restored-wf-{$watchfaceId}",
            'description' => 'Служебная заглушка для восстановления продаж после отката БД. Не отображается в витрине.',
            'price' => $price,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'draft',
            'restored_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->syncAutoIncrement('watchfaces', $watchfaceId);
        $stubWatchfaces++;
        $this->line("  + заглушка watchface #{$watchfaceId} (developer #{$developerId}, price {$price})");

        return Watchface::query()->find($watchfaceId);
    }

    private function resolveStubWatchfaceDeveloperId(int $watchfaceId): ?int
    {
        return app(RestoreStubService::class)->resolveStubWatchfaceDeveloperId($watchfaceId);
    }

    private function syncAutoIncrement(string $table, int $insertedId): void
    {
        $next = $insertedId + 1;
        DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$next}");
    }

    private function parseOrderId(string $orderId): ?array
    {
        if (! preg_match('/^wf-(\d+)-user-(\d+)-(\d+)$/', $orderId, $matches)) {
            return null;
        }

        $watchfaceId = (int) $matches[1];
        $userId = (int) $matches[2];
        if ($watchfaceId <= 0 || $userId <= 0) {
            return null;
        }

        return [
            'watchface_id' => $watchfaceId,
            'user_id' => $userId,
        ];
    }

    private function resolveWatchfacePrice(Watchface $watchface): float
    {
        $price = (float) $watchface->price;
        if ($watchface->hasActiveDiscount() && $watchface->discount_price > 0) {
            $price = (float) $watchface->discount_price;
        }

        return round($price, 2);
    }
}
