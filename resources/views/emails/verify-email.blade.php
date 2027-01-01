@extends('emails.layout')

@section('title', 'Подтверждение email — WatchApps')

@section('content')
    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px;">
        Подтверждение email
    </h1>

    <p style="margin-bottom: 16px;">
        Здравствуйте, <strong>{{ $user->name }}</strong>!
    </p>

    <p style="margin-bottom: 16px;">
        Спасибо за регистрацию на <strong>WatchApps</strong>. Для завершения регистрации и активации вашего аккаунта, пожалуйста, подтвердите ваш email адрес, нажав на кнопку ниже.
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin: 0 auto;">
            <tr>
                <td align="center" bgcolor="#667eea" style="border-radius: 10px;">
                    <a href="{{ $verificationUrl }}" style="display: inline-block; padding: 12px 24px; color: #ffffff; text-decoration: none; font-weight: 600; font-size: 14px;">
                        Подтвердить email
                    </a>
                </td>
            </tr>
        </table>
    </div>

    <p style="margin-bottom: 16px; color: #6b7280; font-size: 14px;">
        Если кнопка не работает, скопируйте и вставьте следующую ссылку в браузер:
    </p>

    <p style="margin-bottom: 24px; word-break: break-all; color: #667eea; font-size: 14px;">
        <a href="{{ $verificationUrl }}" style="color: #667eea; text-decoration: none;">{{ $verificationUrl }}</a>
    </p>

    <div style="background-color: #f3f4f6; border-left: 4px solid #667eea; padding: 16px; margin: 24px 0; border-radius: 4px;">
        <p style="margin: 0; color: #6b7280; font-size: 14px;">
            <strong>Важно:</strong> Эта ссылка действительна в течение 24 часов.
        </p>
    </div>

    <p style="margin-top: 24px; color: #6b7280; font-size: 14px;">
        Если вы не регистрировались на WatchApps, просто проигнорируйте это письмо.
    </p>
@endsection
