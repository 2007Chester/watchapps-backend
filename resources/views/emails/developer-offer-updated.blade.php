@extends('emails.layout')

@section('title', 'Оферта разработчика обновлена')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            Важное уведомление
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        Договор оферты обновлен
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        {{ $developer->brand_name ?? $developer->name ?? 'Разработчик' }}, в консоли разработчика опубликована новая версия договора оферты
        @if(!empty($offerVersion))
            <strong>(v{{ $offerVersion }})</strong>
        @endif
        .
    </p>

    <p style="color: #374151; margin-bottom: 16px;">
        Пожалуйста, ознакомьтесь с обновленной офертой и подтвердите согласие в консоли разработчика.
        В противном случае продажи ваших циферблатов могут быть приостановлены.
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#f59e0b" style="border-radius: 10px;">
                    <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/dashboard" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Открыть консоль разработчика
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px;">
        Если вы уже приняли актуальную оферту, дополнительных действий не требуется.
    </p>
@endsection

