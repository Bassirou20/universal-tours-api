@props(['agence' => null])
{{-- Mise en page commune. Sans « agence » : e-mail de Hironda. Avec : e-mail d'une agence à son client (son nom, son logo). --}}
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
@if($agence)
<x-mail::entete-agence :agence="$agence" />
@else
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
@endif
</x-slot:header>

{{-- Body --}}
{{ $slot }}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{{ $subcopy }}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
@if($agence)
Message envoyé par {{ $agence['nom'] }} avec [Hironda]({{ rtrim(config('app.frontend_url'), '/') }}), le logiciel des agences de voyage.
@else
© {{ date('Y') }} {{ config('app.name', 'Hironda') }}. Tous droits réservés.
@endif
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
