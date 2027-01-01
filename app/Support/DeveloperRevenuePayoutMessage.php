<?php

namespace App\Support;

use Carbon\Carbon;

final class DeveloperRevenuePayoutMessage
{
    public static function build(string $monthKey): string
    {
        $monthPeriod = Carbon::createFromFormat('Y-m', $monthKey)
            ->locale('ru')
            ->translatedFormat('F Y');

        return implode("\n", [
            'Выплата дохода с WatchApps',
            '',
            sprintf('Администратор отметил выплату дохода за период %s (%s).', $monthPeriod, $monthKey),
            '',
            'Пожалуйста, проверьте, поступили ли средства на ваш счёт или карту в соответствии с указанными платёжными реквизитами.',
            '',
            'Если платёж не поступит в течение 24 часов, напишите администратору на admin@watchapps.ru',
        ]);
    }
}
