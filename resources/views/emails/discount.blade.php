@extends('emails.layout')

@section('title', 'Скидка на {{ $watchface->type === "watchface" ? "циферблат" : ($watchface->type === "app" ? "приложение" : "игру") }} от {{ $developer->brand_name ?? $developer->name ?? "Разработчика" }}')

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
        <span style="display: inline-block; background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%); color: #ffffff; padding: 12px 28px; border-radius: 12px; font-size: 32px; font-weight: 700; box-shadow: 0 4px 12px rgba(220, 38, 38, 0.3);">
            -{{ round($watchface->discount_percent ?? (($watchface->price - $watchface->discount_price) / $watchface->price * 100)) }}%
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 10px; text-align: center;">
        🔥 Скидка!
    </h1>

    <h2 style="color: #111827; font-size: 22px; font-weight: 600; margin-bottom: 20px; text-align: center;">
        {{ $watchface->title }}
    </h2>

    <p style="text-align: center; color: #6b7280; font-size: 14px; margin-bottom: 20px;">
        От разработчика: <strong style="color: #111827;">{{ $developer->brand_name ?? $developer->name ?? 'Разработчик' }}</strong>
    </p>

    @php($imageUrl = \App\Services\BroadcastIcon::email($watchface, $imageUrl ?? null))
    @if($imageUrl)
        <div style="text-align: center; margin-bottom: 24px;">
            <img src="{{ $imageUrl }}" alt="{{ $watchface->title }}" style="max-width: 100%; width: 320px; border-radius: 18px; border: 1px solid #fee2e2; box-shadow: 0 15px 30px rgba(220, 38, 38, 0.15);">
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
        <div style="display: inline-flex; align-items: center; gap: 16px; flex-wrap: wrap; justify-content: center;">
            <span style="color: #9ca3af; font-size: 18px; text-decoration: line-through;">
                {{ $watchface->price }} ₽
            </span>
            <span style="color: #dc2626; font-size: 28px; font-weight: 700;">
                {{ $watchface->discount_price }} ₽
            </span>
            <span style="background-color: #fee2e2; color: #dc2626; padding: 6px 14px; border-radius: 6px; font-size: 14px; font-weight: 700;">
                -{{ round($watchface->discount_percent ?? (($watchface->price - $watchface->discount_price) / $watchface->price * 100)) }}%
            </span>
        </div>
    </div>

    @if($watchface->discount_start_at && $watchface->discount_end_at)
    <div style="background-color: #fef3c7; border-left: 4px solid #f59e0b; padding: 12px 16px; margin: 20px 0; border-radius: 4px; text-align: center;">
        <p style="margin: 0; color: #92400e; font-size: 14px;">
            <strong>⏰ Скидка действует:</strong> с {{ \Carbon\Carbon::parse($watchface->discount_start_at)->format('d.m.Y') }} 
            по {{ \Carbon\Carbon::parse($watchface->discount_end_at)->format('d.m.Y') }}
        </p>
    </div>
    @endif

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin: 30px auto;">
        <tr>
            <td style="border-radius: 8px; background: #dc2626;">
                <a href="{{ $watchfaceWebUrl }}" style="display: inline-block; padding: 14px 32px; color: #ffffff !important; text-decoration: none; font-weight: 600; font-size: 16px;">
                    Купить со скидкой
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
