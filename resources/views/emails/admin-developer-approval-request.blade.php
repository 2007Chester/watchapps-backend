@extends('emails.layout')

@section('title', 'Запрос на подтверждение разработчика')

@section('content')
    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px;">
        Новый запрос на подтверждение разработчика
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        Разработчик завершил регистрацию и ожидает подтверждения.
    </p>

    <div style="background-color: #f3f4f6; border-radius: 12px; padding: 18px 20px; margin-bottom: 18px; border: 1px solid #e5e7eb;">
        <p style="margin: 0 0 6px; color: #111827; font-weight: 600;">{{ $developer->brand_name ?? $developer->name ?? 'Без имени' }}</p>
        <p style="margin: 0; color: #6b7280;">Email: {{ $developer->email }}</p>
        @if($developer->telegram_username)
            <p style="margin: 0; color: #6b7280;">Telegram: {{ $developer->telegram_username }}</p>
        @endif
    </div>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin: 30px auto;">
        <tr>
            <td style="border-radius: 8px; background: #667eea;">
                <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/admin/developers" style="display: inline-block; padding: 14px 32px; color: #ffffff !important; text-decoration: none; font-weight: 600; font-size: 16px;">
                    Открыть админку
                </a>
            </td>
        </tr>
    </table>
@endsection
