<x-mail::message>
# {{ $title }}

{!! \Illuminate\Support\Str::markdown($body) !!}

@if($ctaUrl)
<x-mail::button :url="$ctaUrl" color="primary">
{{ $ctaLabel ?: 'En savoir plus' }}
</x-mail::button>
@endif

Merci de votre confiance,
**L'équipe Hironda**
</x-mail::message>
