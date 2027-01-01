@extends('emails.layout')

@section('title', 'Выплата дохода с WatchApps')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #059669 0%, #047857 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            Выплата отмечена
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        Вам произведена выплата с WatchApps
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        {{ $developer->brand_name ?? $developer->name ?? 'Здравствуйте' }}, администратор отметил выплату дохода за период <strong>{{ $monthPeriod }}</strong> ({{ $monthKey }}).
    </p>

    <p style="color: #374151; margin-bottom: 16px;">
        Пожалуйста, проверьте, поступили ли средства на ваш счёт или карту в соответствии с указанными вами платёжными реквизитами.
    </p>

    <p style="color: #374151; margin-bottom: 16px;">
        Если платёж <strong>не поступит в течение 24 часов</strong>, напишите администратору WatchApps на <a href="mailto:admin@watchapps.ru" style="color: #4f46e5; text-decoration: none;">admin@watchapps.ru</a> — мы поможем разобраться.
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
