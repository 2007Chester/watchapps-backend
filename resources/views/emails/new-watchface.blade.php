@extends('emails.layout')

@section('title', 'Новый {{ $watchface->type === "watchface" ? "циферблат" : ($watchface->type === "app" ? "приложение" : "игра") }} от {{ $developer->brand_name ?? $developer->name ?? "Разработчика" }}')

@section('content')
    @php
        if (empty($imageUrl)) {
            $files = $watchface->files ?? collect();
            $iconFile = $files->firstWhere('type', 'icon');
            $imageUrl = $iconFile?->url ?? $iconFile?->thumbnail_url;
        }
        $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        $watchfaceWebUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
        $packageName = config('app.android_package', 'com.watchapps.app');
        $intentUrl = "intent://watchapps.ru/watchface/{$watchface->slug}#Intent;scheme=https;package={$packageName};S.browser_fallback_url=" . urlencode($watchfaceWebUrl) . ";end";
    @endphp

    <div style="text-align: center; margin-bottom: 30px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            🎉 Новый {{ $watchface->type === 'watchface' ? 'циферблат' : ($watchface->type === 'app' ? 'приложение' : 'игра') }}!
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        {{ $watchface->title }}
    </h1>

    <p style="text-align: center; color: #6b7280; font-size: 14px; margin-bottom: 20px;">
        От разработчика: <strong style="color: #111827;">{{ $developer->brand_name ?? $developer->name ?? 'Разработчик' }}</strong>
    </p>

    @php($imageUrl = \App\Services\BroadcastIcon::email($watchface, $imageUrl ?? null))
    @if($imageUrl)
        <div style="text-align: center; margin-bottom: 24px;">
            <img src="{{ $imageUrl }}" alt="{{ $watchface->title }}" style="max-width: 100%; width: 320px; border-radius: 18px; border: 1px solid #e5e7eb; box-shadow: 0 15px 30px rgba(15, 23, 42, 0.15);">
        </div>
    @endif

    @if($watchface->description)
    <div style="background-color: #f9fafb; border-radius: 12px; padding: 20px; margin-bottom: 24px;">
        <p style="color: #374151; font-size: 15px; line-height: 1.7; margin: 0;">
            {!! nl2br(e(\Illuminate\Support\Str::limit($watchface->description, 200))) !!}
        </p>
    </div>
    @endif

    <div style="text-align: center; margin: 24px 0;">
        @if($watchface->is_free)
            <span style="display: inline-block; background-color: #10b981; color: #ffffff; padding: 10px 24px; border-radius: 8px; font-size: 18px; font-weight: 700;">
                Бесплатно
            </span>
        @else
            <span style="display: inline-block; color: #667eea; font-size: 24px; font-weight: 700;">
                {{ $watchface->price }} ₽
            </span>
        @endif
    </div>

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin: 30px auto;">
        <tr>
            <td style="border-radius: 8px; background: #667eea;">
                <a href="{{ $watchfaceWebUrl }}" style="display: inline-block; padding: 14px 32px; color: #ffffff !important; text-decoration: none; font-weight: 600; font-size: 16px;">
                    Посмотреть {{ $watchface->type === 'watchface' ? 'циферблат' : ($watchface->type === 'app' ? 'приложение' : 'игру') }}
                </a>
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <p style="color: #6b7280; font-size: 14px; text-align: center; margin-bottom: 8px;">
        Вы получили это письмо, потому что подписаны на обновления от <strong>{{ $developer->brand_name ?? $developer->name ?? 'разработчика' }}</strong>.
    </p>
    <p style="color: #6b7280; font-size: 14px; text-align: center;">
        Вы можете управлять настройками уведомлений в <a href="{{ config('app.frontend_url', 'https://watchapps.ru') }}/settings" style="color: #667eea; text-decoration: none;">настройках</a>.
    </p>
@endsection
