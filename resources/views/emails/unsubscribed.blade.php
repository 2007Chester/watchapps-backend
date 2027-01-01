<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Отписка — WatchApps</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #0d1117; color: #c9d1d9; margin: 0; padding: 40px 16px; }
        .box { max-width: 420px; margin: 40px auto; background: #161b22; border: 1px solid #30363d; border-radius: 12px; padding: 28px; }
        h1 { margin: 0 0 12px; font-size: 22px; color: #58a6ff; }
        p { margin: 0 0 12px; line-height: 1.5; }
        a { color: #58a6ff; }
    </style>
</head>
<body>
<div class="box">
    @if ($optedOut)
    <h1>Вы отписаны</h1>
    <p>Адрес <strong>{{ $email }}</strong> больше не будет получать маркетинговые письма WatchApps.</p>
    <p>Снова включить рассылку можно в настройках приложения WatchApps или на сайте.</p>
    @else
    <h1>Отписаться от рассылки WatchApps</h1>
    <p>Отключить маркетинговые письма для <strong>{{ $email }}</strong>?</p>
    <form method="post" action="{{ $unsubscribeUrl }}">
        <button type="submit">Отписаться</button>
    </form>
    @endif
    <p><a href="{{ $settingsUrl }}">Настройки уведомлений</a></p>
</div>
</body>
</html>
