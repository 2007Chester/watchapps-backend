@extends('emails.layout')

@section('title', 'Подборка месяца')

@section('content')
    @php
        $monthLabel = $periodStart->locale('ru')->translatedFormat('F Y');
        $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
        $bannerUrl = "{$frontendUrl}/banner/{$banner->slug}";
        $watchfaces = $banner->watchfaces ?? collect();
    @endphp

    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            ⭐ Подборка месяца
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 16px; text-align: center;">
        Лучшие циферблаты за {{ $monthLabel }}
    </h1>

    <p style="text-align: center; color: #6b7280; font-size: 14px; margin-bottom: 20px;">
        Мы собрали самые популярные циферблаты прошлого месяца. Подборка активна одну неделю.
    </p>

    @if($banner->image_url)
        <div style="text-align: center; margin-bottom: 24px;">
            <img src="{{ $banner->image_url }}" alt="{{ $banner->title }}" style="max-width: 100%; width: 420px; border-radius: 18px; border: 1px solid #e5e7eb; box-shadow: 0 15px 30px rgba(15, 23, 42, 0.15);">
        </div>
    @endif

    <div style="text-align: center; margin: 24px 0;">
        <a href="{{ $bannerUrl }}" class="button">Открыть подборку</a>
    </div>

    @if($watchfaces->isNotEmpty())
        <div style="margin-top: 30px;">
            @foreach($watchfaces->take(8) as $watchface)
                @php
                    $iconFile = $watchface->files?->firstWhere('type', 'icon');
                    $imageUrl = $iconFile?->thumbnail_url ?? $iconFile?->url ?? null;
                    $watchfaceUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
                @endphp
                <div style="display: flex; align-items: center; gap: 16px; padding: 12px 0; border-bottom: 1px solid #e5e7eb;">
                    @if($imageUrl)
                        <img src="{{ $imageUrl }}" alt="{{ $watchface->title }}" style="width: 64px; height: 64px; border-radius: 14px; object-fit: cover; border: 1px solid #e5e7eb;">
                    @endif
                    <div>
                        <div style="font-weight: 600; color: #111827;">{{ $watchface->title }}</div>
                        <div style="font-size: 13px; color: #6b7280;">
                            {{ $watchface->developer?->brand_name ?? $watchface->developer?->name ?? 'Разработчик' }}
                        </div>
                        <a href="{{ $watchfaceUrl }}" style="font-size: 13px; color: #667eea; text-decoration: none;">Открыть</a>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <div class="divider"></div>

    <p style="color: #6b7280; font-size: 14px; text-align: center;">
        Вы получили это письмо, потому что зарегистрированы в WatchApps.
    </p>
@endsection
