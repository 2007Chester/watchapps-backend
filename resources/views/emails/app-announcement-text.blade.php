{{ $headline }}

{{ $intro }}

@if(!empty($features))
@if(!empty($featuresTitle))
{{ $featuresTitle }}
@endif
@foreach($features as $feature)
- {{ $feature }}
@endforeach

@endif
{{ $updateLabel }}:
{{ $updateUrl }}

{{ $ctaLabel }}:
{{ $ctaUrl }}

@if(!empty($footerNote))
{{ $footerNote }}

@endif
@include('emails.partials.text-footer')
