@extends('emails.layout')

@section('title', $headline)

@section('content')
    <div style="text-align: center; margin-bottom: 24px;">
        <span style="display: inline-block; background: linear-gradient(135deg, #4DA3FF 0%, #9B3DFF 100%); color: #ffffff; padding: 8px 20px; border-radius: 20px; font-size: 14px; font-weight: 600;">
            Обновление приложения
        </span>
    </div>

    <h1 style="color: #111827; font-size: 24px; font-weight: 700; margin-bottom: 16px; text-align: center;">
        {{ $headline }}
    </h1>

    <div style="text-align: center; margin-bottom: 24px;">
        <img src="{{ $imageUrl }}" alt="{{ $imageAlt }}" style="max-width: 100%; width: 100%; border-radius: 18px; border: 1px solid #e5e7eb; box-shadow: 0 15px 30px rgba(15, 23, 42, 0.15);">
    </div>

    <p style="color: #374151; font-size: 16px; line-height: 1.7; text-align: center; margin-bottom: 20px; white-space: pre-line;">
        {{ $intro }}
    </p>

    @if(!empty($features))
    <div style="background-color: #f8fafc; border-radius: 12px; padding: 20px; margin-bottom: 24px;">
        @if(!empty($featuresTitle))
        <p style="color: #374151; font-size: 15px; line-height: 1.7; margin: 0 0 12px 0;">
            {{ $featuresTitle }}
        </p>
        @endif
        <ul style="color: #374151; font-size: 15px; line-height: 1.8; margin: 0; padding-left: 20px; text-align: left;">
            @foreach($features as $feature)
                <li>{{ $feature }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    <div style="text-align: center; margin: 28px 0 12px;">
        <a href="{{ $updateUrl }}" class="button">{{ $updateLabel }}</a>
    </div>
    <div style="text-align: center; margin: 0 0 28px;">
        <a href="{{ $ctaUrl }}" style="display: inline-block; background: transparent; color: #6366f1 !important; text-decoration: none; padding: 12px 28px; border-radius: 8px; font-weight: 600; border: 2px solid #6366f1;">
            {{ $ctaLabel }}
        </a>
    </div>

    <div class="divider"></div>

    @if(!empty($footerNote))
    <p style="color: #6b7280; font-size: 14px; text-align: center;">
        {{ $footerNote }}
    </p>
    @endif
@endsection
