@extends('emails.layout')

@section('title', 'Платежные данные подтверждены')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            Платежи подтверждены
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        Платежная информация одобрена
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        {{ $developer->brand_name ?? $developer->name ?? 'Коллега' }}, администратор подтвердил вашу платежную информацию.
    </p>

    <p style="color: #374151; margin-bottom: 16px;">
        Теперь вы можете публиковать платные циферблаты. Если возникнут вопросы, напишите на <a href="mailto:admin@watchapps.ru" style="color: #4f46e5; text-decoration: none;">admin@watchapps.ru</a>.
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#667eea" style="border-radius: 10px;">
                    <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/dashboard" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Открыть панель разработчика
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px;">
        Спасибо, что развиваете WatchApps вместе с нами.
    </p>
@endsection
