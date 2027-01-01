<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'tinkoff' => [
        'terminal_key' => env('TINKOFF_TERMINAL_KEY'),
        'password' => env('TINKOFF_PASSWORD'),
        // eacq API: https://developer.tbank.ru/eacq/api
        'api_base' => env('TINKOFF_API_BASE', 'https://securepay.tinkoff.ru'),
    ],

    'vip' => [
        // Месяц: 100 ₽; год: 840 ₽ (−30% от 1200 = 100×12)
        'price_month_rub' => (float) env('VIP_PRICE_MONTH_RUB', env('VIP_PRICE_RUB', 100)),
        'price_year_rub' => (float) env('VIP_PRICE_YEAR_RUB', 840),
        /** @deprecated используйте price_month_rub */
        'price_rub' => (float) env('VIP_PRICE_RUB', 100),
    ],

    'telegram' => [
        'proxy' => env('TELEGRAM_PROXY'),
        // TELEGRAM_SALES_BOT_TOKEN/USERNAME позволят использовать отдельный бот для рассылок разработчикам,
        // а при их отсутствии сервис вернётся к общим TELEGRAM_BOT_* переменным.
        'bot_token' => env('TELEGRAM_SALES_BOT_TOKEN', env('TELEGRAM_BOT_TOKEN')),
        'bot_username' => env('TELEGRAM_SALES_BOT_USERNAME', env('TELEGRAM_BOT_USERNAME')),
        'bot_start_payload' => env('TELEGRAM_BOT_START_PAYLOAD', 'verify'),
        // Отдельный бот для публичных постов (новинки/скидки).
        'broadcast_bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'broadcast_bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'api_base_url' => env('TELEGRAM_API_BASE_URL', 'https://api.telegram.org'),
        'sales_webhook_url' => env('TELEGRAM_SALES_WEBHOOK_URL'),
        'broadcast_webhook_url' => env('TELEGRAM_BROADCAST_WEBHOOK_URL'),
        // Если Telegram не достучится до сервера (Connection timed out на webhook) —
        // входящие апдейты забираем через getUpdates.
        'sales_use_polling' => filter_var(env('TELEGRAM_SALES_USE_POLLING', true), FILTER_VALIDATE_BOOLEAN),
        // Прокси картинок для OG: Telegram media-fetchers не скачивают файлы с watchapps.ru
        // (sendPhoto → "failed to get HTTP URL content"), а wsrv.nl — скачивают.
        'og_image_proxy' => env('TELEGRAM_OG_IMAGE_PROXY', 'https://wsrv.nl'),
    ],

    'max' => [
        // MAX_BROADCAST_BOT_TOKEN для публичных постов (новинки/скидки) в группы и каналы MAX
        'bot_token' => env('MAX_BROADCAST_BOT_TOKEN', env('MAX_BOT_TOKEN')),
        // MAX_SALES_BOT_TOKEN для отчётов разработчикам о покупках
        'sales_bot_token' => env('MAX_SALES_BOT_TOKEN', env('MAX_BOT_TOKEN')),
        'sales_bot_username' => env('MAX_SALES_BOT_USERNAME'),
        'bot_start_payload' => env('MAX_BOT_START_PAYLOAD', 'verify'),
        'sales_webhook_url' => env('MAX_SALES_WEBHOOK_URL'),
        // Согласно документации: https://platform-api.max.ru (без /v1)
        'api_url' => env('MAX_API_URL', 'https://platform-api.max.ru'),
    ],

    'vk' => [
        // Access token группы ВКонтакте (с правами wall, photos)
        'access_token' => env('VK_ACCESS_TOKEN'),
        // ID группы (только цифры, без минуса)
        'group_id' => env('VK_GROUP_ID'),
    ],

    'cbr' => [
        'url' => env('CBR_RATES_URL', 'https://www.cbr-xml-daily.ru/daily_json.js'),
        'fallback_usd' => (float) env('CBR_FALLBACK_USD', 90),
        'fallback_eur' => (float) env('CBR_FALLBACK_EUR', 98),
    ],

];
