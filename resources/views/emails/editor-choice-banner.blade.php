@extends('emails.layout')

@section('title', 'Выбор редакции')

@section('content')
    @php
        $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        $bannerUrl = "{$frontendUrl}/banner/{$banner->slug}";
        $watchfaces = $banner->watchfaces ?? collect();
    @endphp

    <!-- Бейдж -->
    <div style="text-align: center; margin-bottom: 28px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #ffffff; padding: 10px 24px; border-radius: 24px; font-size: 14px; font-weight: 700; letter-spacing: 0.3px; box-shadow: 0 4px 14px rgba(102, 126, 234, 0.4);">
            ✨ Выбор редакции
        </span>
    </div>

    <!-- Заголовок -->
    <h1 style="color: #111827; font-size: 26px; font-weight: 800; margin-bottom: 12px; text-align: center; letter-spacing: -0.5px; line-height: 1.2;">
        {{ $banner->title ?: 'Новая подборка циферблатов' }}
    </h1>
    <p style="text-align: center; color: #6b7280; font-size: 15px; margin-bottom: 28px; max-width: 480px; margin-left: auto; margin-right: auto;">
        Редакция Watch Apps собрала для вас подборку — откройте и выберите циферблаты для своих часов.
    </p>

    <!-- Баннер -->
    @if($banner->image_url)
        <div style="text-align: center; margin-bottom: 28px;">
            <a href="{{ $bannerUrl }}" style="text-decoration: none; display: inline-block; border-radius: 20px; overflow: hidden; box-shadow: 0 20px 40px rgba(15, 23, 42, 0.12), 0 4px 12px rgba(0,0,0,0.08); border: 1px solid rgba(229, 231, 235, 0.8);">
                <img src="{{ $banner->image_url }}" alt="{{ $banner->title }}" style="display: block; max-width: 100%; width: 520px; height: auto; vertical-align: top;">
            </a>
        </div>
    @endif

    <!-- Кнопка перехода -->
    <div style="text-align: center; margin: 28px 0 36px;">
        <a href="{{ $bannerUrl }}" style="display: inline-block; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #ffffff !important; text-decoration: none; padding: 16px 40px; border-radius: 14px; font-weight: 700; font-size: 16px; box-shadow: 0 8px 24px rgba(102, 126, 234, 0.35); letter-spacing: 0.2px;">
            Открыть подборку
        </a>
    </div>

    @if($watchfaces->isNotEmpty())
        <!-- Секция циферблатов -->
        <div style="margin-top: 36px; padding-top: 32px; border-top: 1px solid #e5e7eb;">
            <h2 style="font-size: 18px; font-weight: 700; color: #111827; margin-bottom: 20px; text-align: center; letter-spacing: -0.3px;">
                Циферблаты в подборке
            </h2>
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width: 560px; margin: 0 auto;">
                @foreach($watchfaces->take(8) as $index => $watchface)
                    @php
                        $iconFile = $watchface->files?->firstWhere('type', 'icon');
                        $imageUrl = $iconFile?->thumbnail_url ?? $iconFile?->url ?? null;
                        $watchfaceUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
                        $developerName = $watchface->developer?->brand_name ?? $watchface->developer?->name ?? 'Разработчик';
                    @endphp
                    <tr>
                        <td style="padding: 14px 0; border-bottom: 1px solid #f3f4f6;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                                <tr>
                                    <td width="80" style="vertical-align: middle;">
                                        @if($imageUrl)
                                            <a href="{{ $watchfaceUrl }}" style="text-decoration: none;">
                                                <img src="{{ $imageUrl }}" alt="{{ $watchface->title }}" style="width: 72px; height: 72px; border-radius: 16px; object-fit: cover; border: 1px solid #e5e7eb; display: block;">
                                            </a>
                                        @else
                                            <div style="width: 72px; height: 72px; border-radius: 16px; background: linear-gradient(135deg, #e0e7ff 0%, #ddd6fe 100%); border: 1px solid #e5e7eb;"></div>
                                        @endif
                                    </td>
                                    <td style="vertical-align: middle; padding-left: 16px;">
                                        <a href="{{ $watchfaceUrl }}" style="text-decoration: none; color: #111827;">
                                            <div style="font-weight: 700; font-size: 15px; color: #111827; margin-bottom: 2px;">{{ $watchface->title }}</div>
                                            <div style="font-size: 13px; color: #6b7280;">{{ $developerName }}</div>
                                            <span style="display: inline-block; margin-top: 6px; font-size: 13px; font-weight: 600; color: #667eea;">Открыть →</span>
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                @endforeach
            </table>

            <!-- Повторная кнопка -->
            <div style="text-align: center; margin-top: 28px;">
                <a href="{{ $bannerUrl }}" style="display: inline-block; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #ffffff !important; text-decoration: none; padding: 14px 32px; border-radius: 12px; font-weight: 600; font-size: 15px; box-shadow: 0 6px 20px rgba(102, 126, 234, 0.3);">
                    Перейти к подборке
                </a>
            </div>
        </div>
    @endif

    <div class="divider" style="margin-top: 36px;"></div>

    <p style="color: #9ca3af; font-size: 13px; text-align: center;">
        Вы получили это письмо, потому что зарегистрированы в Watch Apps.
    </p>
@endsection
