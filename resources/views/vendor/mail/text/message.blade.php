@props(['agence' => null])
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
            Message envoyé par {{ $agence['nom'] }} avec Hironda.
@else
            © {{ date('Y') }} {{ config('app.name', 'Hironda') }}. Tous droits réservés.
@endif
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
