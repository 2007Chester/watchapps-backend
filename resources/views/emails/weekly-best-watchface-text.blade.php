@php
    $developerName = $developer->brand_name ?? $developer->name ?? 'Разработчик';
    $frontendUrl = rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/');
    $watchfaceWebUrl = "{$frontendUrl}/watchface/{$watchface->slug}";
@endphp
Лучший циферблат недели

{{ $watchface->title }}
Период: {{ $periodLabel }}
От: {{ $developerName }}

@if($watchface->is_free)
Бесплатно
@else
Цена: {{ $watchface->price }} ₽
@endif

@if(!empty($watchface->description))
{{ \Illuminate\Support\Str::limit($watchface->description, 220) }}

@endif
Открыть циферблат:
{{ $watchfaceWebUrl }}

Вы получили это письмо, потому что зарегистрированы в Watch Apps.
@include('emails.partials.text-footer')
