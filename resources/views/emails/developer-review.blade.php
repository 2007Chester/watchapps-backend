@extends('emails.layout')

@section('title', $updated ? 'Отзыв обновлен' : 'Новый отзыв')

@section('content')
    @php
        $watchface = $rating->watchface;
        $user = $rating->user;
        $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        $watchfaceWebUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
    @endphp

    <h1 style="color: #111827; font-size: 22px; font-weight: 700; margin-bottom: 16px;">
        {{ $updated ? 'Отзыв обновлен' : 'Новый отзыв' }} на «{{ $watchface->title }}»
    </h1>

    <p style="margin-bottom: 14px;">
        Пользователь: <strong>{{ $user->name ?? 'Покупатель' }}</strong>
    </p>

    <p style="margin-bottom: 14px;">
        Оценка: <strong>{{ $rating->rating }}/5</strong>
    </p>

    @if($rating->comment)
        <div style="background-color: #f9fafb; border-radius: 10px; padding: 16px; margin-bottom: 18px;">
            <p style="margin: 0; color: #374151;">
                {{ $rating->comment }}
            </p>
        </div>
    @endif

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
        Вы получили это письмо, потому что являетесь разработчиком этого циферблата.
    </p>
@endsection
