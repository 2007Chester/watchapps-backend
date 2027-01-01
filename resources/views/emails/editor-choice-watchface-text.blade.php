Выбор редакции: {{ $watchface->title }}

От разработчика: {{ $developer->brand_name ?? $developer->name ?? 'Разработчик' }}

@if($watchface->description)
{{ Str::limit($watchface->description, 220) }}

@endif
@if($watchface->is_free)
Цена: Бесплатно
@else
Цена: {{ $watchface->price }} ₽
@endif

Открыть: {{ rtrim(config('app.frontend_url', 'https://watchapps.ru'), '/') }}/watchface/{{ $watchface->slug }}@if(!empty($campaignId))?campaign_id={{ (int) $campaignId }}@endif

—
Вы получили это письмо, потому что зарегистрированы в WatchApps.
