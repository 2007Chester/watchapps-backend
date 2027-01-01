<?php

return [
    /*
    | Служебный аккаунт для заглушек циферблатов с неизвестным владельцем.
    */
    'unknown_developer_email' => 'restored-developer-unknown@internal.watchapps',
    'unknown_developer_name' => 'Неизвестный разработчик (восстановление)',

    /*
    | Переопределение developer_id для заглушек циферблатов при восстановлении продаж.
    | По умолчанию берётся developer_id ближайшего существующего циферблата с меньшим id.
    | Значение "unknown" — служебный аккаунт выше.
    */
    'stub_watchface_developers' => [
        // Подтверждено скрином Telegram GENOME от 14.07: баланс после Lakker = 3847.90 = июль без #802 + 485.10
        802 => 392, // GENOME
        805 => 2091, // VYRON
    ],
];
