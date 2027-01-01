@extends('emails.layout')

@section('title', 'Восстановление пароля — WatchApps')

@section('content')
    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px;">
        Восстановление пароля
    </h1>

    <p style="margin-bottom: 16px;">
        Здравствуйте!
    </p>

    <p style="margin-bottom: 16px;">
        Мы получили запрос на восстановление пароля для вашего аккаунта на <strong>WatchApps</strong>. Если это были вы, нажмите на кнопку ниже, чтобы установить новый пароль.
    </p>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin: 30px auto;">
        <tr>
            <td style="border-radius: 8px; background: #10b981;">
                <a href="{{ $resetLink }}" style="display: inline-block; padding: 14px 32px; color: #ffffff !important; text-decoration: none; font-weight: 600; font-size: 16px;">
                    Восстановить пароль
                </a>
            </td>
        </tr>
    </table>

    <p style="margin-bottom: 16px; color: #6b7280; font-size: 14px;">
        Если кнопка не работает, скопируйте и вставьте следующую ссылку в браузер:
    </p>

    <p style="margin-bottom: 24px; word-break: break-all; color: #667eea; font-size: 14px;">
        <a href="{{ $resetLink }}" style="color: #667eea; text-decoration: none;">{{ $resetLink }}</a>
    </p>

    <div style="background-color: #fef3c7; border-left: 4px solid #f59e0b; padding: 16px; margin: 24px 0; border-radius: 4px;">
        <p style="margin: 0; color: #92400e; font-size: 14px;">
            <strong>Важно:</strong> Эта ссылка действительна в течение 60 минут. После истечения срока действия вам нужно будет запросить новую ссылку.
        </p>
    </div>

    <div style="background-color: #fee2e2; border-left: 4px solid #dc2626; padding: 16px; margin: 24px 0; border-radius: 4px;">
        <p style="margin: 0; color: #991b1b; font-size: 14px;">
            <strong>Безопасность:</strong> Если вы не запрашивали восстановление пароля, просто проигнорируйте это письмо. Ваш пароль останется без изменений.
        </p>
    </div>

    <p style="margin-top: 24px; color: #6b7280; font-size: 14px;">
        Если у вас возникли проблемы, свяжитесь с нашей службой поддержки.
    </p>
@endsection


