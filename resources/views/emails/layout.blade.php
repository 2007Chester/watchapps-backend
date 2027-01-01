<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>@yield('title', 'Watch Apps')</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
            line-height: 1.6;
            color: #1f2937;
            background-color: #f3f4f6;
            padding: 0;
            margin: 0;
        }
        .email-wrapper {
            max-width: 600px;
            margin: 0 auto;
            background-color: #ffffff;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08);
        }
        .email-header {
            background: linear-gradient(135deg, #4DA3FF 0%, #7C3AED 48%, #9B3DFF 100%);
            padding: 28px 28px 32px;
            text-align: center;
        }
        .brand-row {
            display: inline-block;
            text-align: left;
            vertical-align: middle;
        }
        .brand-icon-wrap {
            display: inline-block;
            vertical-align: middle;
            width: 52px;
            height: 52px;
            border-radius: 16px;
            background: rgba(255, 255, 255, 0.95);
            box-shadow: 0 8px 20px rgba(15, 23, 42, 0.18);
            overflow: hidden;
            line-height: 0;
        }
        .brand-icon {
            width: 52px;
            height: 52px;
            display: block;
            border: 0;
        }
        .brand-text {
            display: inline-block;
            vertical-align: middle;
            margin-left: 12px;
            text-align: left;
        }
        .brand-name {
            font-size: 22px;
            font-weight: 700;
            color: #ffffff;
            letter-spacing: -0.3px;
            line-height: 1.2;
            text-decoration: none;
        }
        .brand-tagline {
            margin-top: 4px;
            font-size: 13px;
            color: rgba(255, 255, 255, 0.9);
            line-height: 1.3;
        }
        .email-body {
            padding: 36px 30px;
        }
        .email-content {
            color: #374151;
            font-size: 16px;
            line-height: 1.7;
        }
        .button {
            display: inline-block;
            background: linear-gradient(135deg, #4DA3FF 0%, #9B3DFF 100%);
            color: #ffffff !important;
            text-decoration: none;
            padding: 14px 32px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 16px;
            text-align: center;
            margin: 20px 0;
        }
        .button-secondary {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        }
        .button-danger {
            background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
        }
        .email-footer {
            background-color: #f9fafb;
            padding: 28px 30px;
            text-align: center;
            border-top: 1px solid #e5e7eb;
        }
        .footer-text {
            color: #6b7280;
            font-size: 14px;
            line-height: 1.6;
            margin-bottom: 10px;
        }
        .footer-link {
            color: #7C3AED;
            text-decoration: none;
        }
        .divider {
            height: 1px;
            background-color: #e5e7eb;
            margin: 30px 0;
        }
        @media only screen and (max-width: 600px) {
            .email-body {
                padding: 28px 18px;
            }
            .email-header {
                padding: 24px 18px 28px;
            }
            .brand-name {
                font-size: 20px;
            }
        }
    </style>
</head>
<body style="padding: 24px 12px; background-color: #f3f4f6;">
    @php
        $siteUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        // Важно: https://watchapps.ru/logo.png отдаётся Next.js как text/html —
        // многие почтовые клиенты такую «картинку» не показывают.
        if (empty($logoUrl)) {
            $logoUrl = config(
                'app.logo_url',
                rtrim(config('app.url', 'https://watchapps.ru'), '/') . '/storage/brand/logo-email.jpg'
            );
        }
    @endphp
    <div class="email-wrapper">
        <!-- Header: как на сайте — иконка + название -->
        <div class="email-header">
            <a href="{{ $siteUrl }}" style="text-decoration: none; color: inherit; display: inline-block;">
                <!-- table для Outlook / старых клиентов -->
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin: 0 auto;">
                    <tr>
                        <td style="vertical-align: middle; padding-right: 12px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse: separate;">
                                <tr>
                                    <td width="52" height="52" bgcolor="#ffffff" style="width: 52px; height: 52px; background-color: #ffffff; border-radius: 16px; text-align: center;">
                                        <img
                                            src="{{ $logoUrl }}"
                                            alt="Watch Apps"
                                            width="52"
                                            height="52"
                                            border="0"
                                            style="display: block; width: 52px; height: 52px; border: 0; outline: none; text-decoration: none; border-radius: 16px;"
                                        >
                                    </td>
                                </tr>
                            </table>
                        </td>
                        <td style="vertical-align: middle; text-align: left;">
                            <div style="font-size: 22px; font-weight: 700; color: #ffffff; letter-spacing: -0.3px; line-height: 1.2; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;">
                                Watch Apps
                            </div>
                            <div style="margin-top: 4px; font-size: 13px; color: #f3e8ff; line-height: 1.35; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;">
                                Маркетплейс циферблатов для Wear OS
                            </div>
                        </td>
                    </tr>
                </table>
            </a>
        </div>

        <!-- Body -->
        <div class="email-body">
            <div class="email-content">
                @yield('content')
            </div>
        </div>

        <!-- Footer -->
        <div class="email-footer">
            <p class="footer-text">
                <strong>Watch Apps</strong> — маркетплейс циферблатов для Wear OS
            </p>
            <p class="footer-text" style="margin-top: 15px;">
                <a href="{{ $siteUrl }}" class="footer-link">Перейти на сайт</a> |
                <a href="{{ $siteUrl }}/settings" class="footer-link">Настройки</a> |
                <a href="{{ $siteUrl }}/privacy-policy" class="footer-link">Политика конфиденциальности</a>
            </p>
            <p class="footer-text" style="margin-top: 15px; font-size: 12px; color: #9ca3af;">
                © {{ date('Y') }} Watch Apps. Все права защищены.
            </p>
        </div>
    </div>
</body>
</html>
