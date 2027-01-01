@php
    $typeName = match($watchface->type ?? 'watchface') {
        'app' => 'приложение',
        'game' => 'игра',
        default => 'циферблат',
    };
    $developerName = $developer->brand_name ?? $developer->name ?? 'Разработчик';
    $percent = round($watchface->discount_percent ?? ((($watchface->price ?: 0) > 0)
        ? (($watchface->price - $watchface->discount_price) / $watchface->price * 100)
        : 0));
    $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
    $watchfaceWebUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
@endphp
Скидка {{ $percent }}% на {{ $typeName }} в Watch Apps

{{ $watchface->title }}
От: {{ $developerName }}

Было: {{ $watchface->price }} ₽
Сейчас: {{ $watchface->discount_price }} ₽ (−{{ $percent }}%)

@if(!empty($watchface->description))
{{ \Illuminate\Support\Str::limit($watchface->description, 200) }}

@endif
Купить со скидкой:
{{ $watchfaceWebUrl }}

Вы получили это письмо, потому что подписаны на обновления от {{ $developerName }}.
@include('emails.partials.text-footer')
