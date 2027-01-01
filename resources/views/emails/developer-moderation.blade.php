@extends('emails.layout')

@section('title', $action === 'banned' ? 'Аккаунт разработчика заблокирован' : 'Аккаунт разработчика разблокирован')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, {{ $action === 'banned' ? '#dc2626' : '#10b981' }} 0%, {{ $action === 'banned' ? '#ef4444' : '#059669' }} 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            {{ $action === 'banned' ? 'Аккаунт заблокирован' : 'Аккаунт активен' }}
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        {{ $action === 'banned' ? 'Мы временно ограничили ваш доступ' : 'Доступ к аккаунту восстановлен' }}
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        {{ $developer->brand_name ?? $developer->name ?? 'Коллега' }}, модераторы WatchApps {{ $action === 'banned' ? 'были вынуждены временно заблокировать ваш аккаунт разработчика.' : 'сняли блокировку с вашего аккаунта разработчика.' }}
    </p>

    @if(!empty($reason))
        <div style="background-color: #fef2f2; border-radius: 12px; padding: 18px 20px; margin-bottom: 18px; border: 1px solid #fee2e2;">
            <p style="color: #b91c1c; font-weight: 600; margin-bottom: 6px;">Причина:</p>
            <p style="color: #7f1d1d;">{{ $reason }}</p>
        </div>
    @endif

    <p style="color: #374151; margin-bottom: 16px;">
        @if($action === 'banned')
            Все ваши циферблаты скрыты из магазина до выяснения обстоятельств. Если вы считаете блокировку ошибочной, ответьте на это письмо или напишите на <a href="mailto:admin@watchapps.ru" style="color: #4f46e5; text-decoration: none;">admin@watchapps.ru</a>.
        @else
            Циферблаты снова доступны для публикации. Вы можете продолжить работу в панели разработчика.
        @endif
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="{{ $action === 'banned' ? '#dc2626' : '#10b981' }}" style="border-radius: 10px;">
                    <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/dashboard" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Перейти в панель разработчика
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px;">
        Если у вас остались вопросы, команда модерации всегда готова помочь.
    </p>
@endsection
