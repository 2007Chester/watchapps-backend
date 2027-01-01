@extends('emails.layout')

@section('title', 'Запрос на подтверждение платежной информации')

@section('content')
    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px;">
        Запрос на подтверждение платежной информации
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        Разработчик отправил платежную информацию на подтверждение.
    </p>

    <div style="background-color: #f3f4f6; border-radius: 12px; padding: 18px 20px; margin-bottom: 18px; border: 1px solid #e5e7eb;">
        <p style="margin: 0 0 6px; color: #111827; font-weight: 600;">{{ $developer->brand_name ?? $developer->name ?? 'Без имени' }}</p>
        <p style="margin: 0; color: #6b7280;">Email: {{ $developer->email }}</p>
        @if($developer->telegram_username)
            <p style="margin: 0; color: #6b7280;">Telegram: {{ $developer->telegram_username }}</p>
        @endif
    </div>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#10b981" style="border-radius: 10px;">
                    <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/admin/developers" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Открыть админку
                    </a>
                </td>
            </tr>
        </table>
    </div>
@endsection
