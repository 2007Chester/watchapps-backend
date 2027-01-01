@extends('emails.layout')

@section('title', $action === 'banned' ? 'Аккаунт заблокирован' : 'Аккаунт разблокирован')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, {{ $action === 'banned' ? '#dc2626' : '#10b981' }} 0%, {{ $action === 'banned' ? '#ef4444' : '#059669' }} 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            {{ $action === 'banned' ? 'Аккаунт заблокирован' : 'Аккаунт активен' }}
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        {{ $action === 'banned' ? 'Доступ к аккаунту ограничен' : 'Доступ восстановлен' }}
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        {{ $user->name ?? 'Здравствуйте' }}, модераторы WatchApps {{ $action === 'banned' ? 'временно заблокировали ваш аккаунт.' : 'сняли блокировку с вашего аккаунта.' }}
    </p>

    @if(!empty($reason))
        <div style="background-color: #fef2f2; border-radius: 12px; padding: 18px 20px; margin-bottom: 18px; border: 1px solid #fee2e2;">
            <p style="color: #b91c1c; font-weight: 600; margin-bottom: 6px;">Причина:</p>
            <p style="color: #7f1d1d;">{{ $reason }}</p>
        </div>
    @endif

    <p style="color: #374151; margin-bottom: 16px;">
        @if($action === 'banned')
            Если вы считаете блокировку ошибочной, ответьте на это письмо или напишите на <a href="mailto:support@watchapps.ru" style="color: #4f46e5; text-decoration: none;">support@watchapps.ru</a>.
        @else
            Теперь вы снова можете пользоваться приложением и сайтом WatchApps.
        @endif
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="{{ $action === 'banned' ? '#dc2626' : '#10b981' }}" style="border-radius: 10px;">
                    <a href="{{ config('app.frontend_url', 'https://watchapps.ru') }}" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Перейти на сайт WatchApps
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px;">
        Если у вас остались вопросы, мы всегда готовы помочь.
    </p>
@endsection
