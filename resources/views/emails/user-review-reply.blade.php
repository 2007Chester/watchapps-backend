@extends('emails.layout')

@section('title', $updated ? 'Обновлен ответ разработчика' : 'Ответ разработчика')

@section('content')
    @php
        $rating = $reply->rating;
        $watchface = $rating->watchface;
        $developer = $reply->developer;
        $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        $watchfaceWebUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
    @endphp

    <h1 style="color: #111827; font-size: 22px; font-weight: 700; margin-bottom: 16px;">
        {{ $updated ? 'Разработчик обновил ответ' : 'Разработчик ответил на ваш отзыв' }}
    </h1>

    <p style="margin-bottom: 14px;">
        Циферблат: <strong>{{ $watchface->title }}</strong>
    </p>

    <p style="margin-bottom: 14px;">
        Разработчик: <strong>{{ $developer->brand_name ?? $developer->name ?? 'Разработчик' }}</strong>
    </p>

    <div style="background-color: #f9fafb; border-radius: 10px; padding: 16px; margin-bottom: 18px;">
        <p style="margin: 0; color: #374151;">
            {{ $reply->reply }}
        </p>
    </div>

    <div style="text-align: center; margin: 20px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#667eea" style="border-radius: 10px;">
                    <a href="{{ $watchfaceWebUrl }}" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Открыть циферблат
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px; margin-top: 10px;">
        Настройки уведомлений можно изменить в личном кабинете.
    </p>
@endsection
