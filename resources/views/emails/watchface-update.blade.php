@extends('emails.layout')

@section('title', 'Доступно обновление: ' . $watchface->title)

@section('content')
    @php
        $files = $watchface->files ?? collect();
        $iconFile = $files->firstWhere('type', 'icon');
        $imageUrl = $iconFile?->url ?? $iconFile?->thumbnail_url;
        $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        $watchfaceWebUrl = $frontendUrl . '/watchface/' . $watchface->slug;
    @endphp

    <div style="text-align: center; margin-bottom: 30px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            Доступно обновление
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 20px; text-align: center;">
        {{ $watchface->title }}
    </h1>

    <p style="text-align: center; color: #6b7280; font-size: 14px; margin-bottom: 20px;">
        Разработчик <strong style="color: #111827;">{{ $developer->brand_name ?? $developer->name ?? 'Разработчик' }}</strong> выпустил новую версию. Установите обновление в приложении Watch Apps или на сайте.
    </p>

    @php($imageUrl = \App\Services\BroadcastIcon::email($watchface, $imageUrl ?? null))
    @if($imageUrl)
        <div style="text-align: center; margin-bottom: 24px;">
            <img src="{{ $imageUrl }}" alt="{{ $watchface->title }}" style="max-width: 100%; width: 200px; border-radius: 18px; border: 1px solid #e5e7eb;">
        </div>
    @endif

    <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center" style="margin: 30px auto;">
        <tr>
            <td style="border-radius: 8px; background: #10b981;">
                <a href="{{ $watchfaceWebUrl }}" style="display: inline-block; padding: 14px 32px; color: #ffffff !important; text-decoration: none; font-weight: 600; font-size: 16px;">
                    Открыть страницу циферблата
                </a>
            </td>
        </tr>
    </table>

    <p style="text-align: center; color: #9ca3af; font-size: 12px; margin-top: 24px;">
        Watch Apps — каталог циферблатов для Wear OS
    </p>
@endsection
