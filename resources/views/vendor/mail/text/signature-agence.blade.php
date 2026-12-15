@props(['agence'])
{{ $agence['nom'] }}
@if(! empty($agence['telephone']))
Tél. {{ $agence['telephone'] }}
@endif
@if(! empty($agence['email']))
{{ $agence['email'] }}
@endif
@if(! empty($agence['adresse']))
{{ $agence['adresse'] }}
@endif
