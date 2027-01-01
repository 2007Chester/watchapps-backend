@php
    $siteUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
@endphp

--
Watch Apps — маркетплейс циферблатов для Wear OS
Сайт: {{ $siteUrl }}
Настройки уведомлений: {{ $siteUrl }}/settings
