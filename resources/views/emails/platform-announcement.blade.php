<x-mail::message>
# {{ $title }}

Bonjour,

{!! \Illuminate\Support\Str::markdown($body) !!}

@if($ctaUrl)
<x-mail::button :url="$ctaUrl">
{{ $ctaLabel ?: 'En savoir plus' }}
</x-mail::button>
@endif

Merci de votre confiance,

<x-mail::signature />

<x-mail::subcopy>
Vous recevez cet e-mail parce que votre agence utilise Hironda. Il concerne le fonctionnement de votre compte.
</x-mail::subcopy>
</x-mail::message>
