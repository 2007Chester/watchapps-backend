@php
    $typeName = match($watchface->type ?? 'watchface') {
        'app' => 'приложение',
        'game' => 'игра',
        default => 'циферблат',
    };
    $developerName = $developer->brand_name ?? $developer->name ?? 'Разработчик';
    $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
    $watchfaceWebUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
@endphp
Новый {{ $typeName }} в Watch Apps

{{ $watchface->title }}
От: {{ $developerName }}

@if($watchface->is_free)
Бесплатно
@else
Цена: {{ $watchface->price }} ₽
@endif

@if(!empty($watchface->description))
{{ \Illuminate\Support\Str::limit($watchface->description, 200) }}

@endif
Посмотреть:
{{ $watchfaceWebUrl }}

Вы получили это письмо, потому что подписаны на обновления от {{ $developerName }}.
@include('emails.partials.text-footer')
