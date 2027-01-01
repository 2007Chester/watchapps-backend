@extends('emails.layout')

@section('title', $action === 'banned' ? 'Циферблат снят с публикации' : 'Циферблат снова доступен')

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, {{ $action === 'banned' ? '#f97316' : '#10b981' }} 0%, {{ $action === 'banned' ? '#ea580c' : '#059669' }} 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            {{ $action === 'banned' ? 'Циферблат скрыт' : 'Циферблат опубликован' }}
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        {{ $watchface->title }}
    </h1>

    <p style="color: #374151; margin-bottom: 16px;">
        Команда модерации WatchApps {{ $action === 'banned' ? 'временно скрыла ваш циферблат из каталога.' : 'сняла ограничения и вернула циферблат в каталог.' }}
    </p>

    @if(!empty($reason))
        <div style="background-color: #fff7ed; border-radius: 12px; padding: 18px 20px; margin-bottom: 18px; border: 1px solid #fed7aa;">
            <p style="color: #c2410c; font-weight: 600; margin-bottom: 6px;">Причина:</p>
            <p style="color: #9a3412;">{{ $reason }}</p>
        </div>
    @endif

    <p style="color: #374151; margin-bottom: 16px;">
        @if($action === 'banned')
            Исправьте указанные замечания и свяжитесь с модерацией для повторной проверки. После проверки циферблат снова будет опубликован.
        @else
            Он уже доступен пользователям и отображается в магазине.
        @endif
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#667eea" style="border-radius: 10px;">
                    <a href="{{ rtrim(config('app.dev_console_url', config('app.frontend_url', 'https://watchapps.ru')), '/') }}/dev/watchfaces/{{ $watchface->id }}/edit" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Открыть в панели разработчика
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="color: #6b7280; font-size: 14px;">
        Если потребуется помощь, ответьте на это письмо или напишите на <a href="mailto:admin@watchapps.ru" style="color: #4f46e5; text-decoration: none;">admin@watchapps.ru</a>.
    </p>
@endsection
