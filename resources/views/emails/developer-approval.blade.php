@extends('emails.layout')

@section('title', 'Аккаунт разработчика подтвержден')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            Аккаунт подтвержден
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        Добро пожаловать в WatchApps
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        {{ $developer->brand_name ?? $developer->name ?? 'Коллега' }}, ваш аккаунт разработчика подтвержден администратором.
    </p>

    <p style="color: #374151; margin-bottom: 16px;">
        Теперь вы можете создавать и публиковать циферблаты. Если вам нужна помощь, напишите на <a href="mailto:admin@watchapps.ru" style="color: #4f46e5; text-decoration: none;">admin@watchapps.ru</a>.
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#10b981" style="border-radius: 10px;">
                    <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/dashboard" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Перейти в панель разработчика
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px;">
        Желаем успешных публикаций!
    </p>
@endsection
