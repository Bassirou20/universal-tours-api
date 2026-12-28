<x-mail::message>
# Bonjour{{ $membre->prenom ? ' ' . $membre->prenom : '' }},

{{ $intro }}

@foreach($sortes as $s)
**{{ ucfirst($s['titre']) }}**

@foreach($s['lignes'] as $l)
- **{{ $l['nom'] }}**{{ $l['quoi'] ? ' : ' . $l['quoi'] : '' }}
@endforeach
@if($s['dePlus'] > 0)
- Et {{ $s['dePlus'] }} de plus dans l'application.
@endif

@endforeach
<x-mail::button :url="$url">
{{ $bouton }}
</x-mail::button>

{{ $pied }}

<x-mail::signature />
</x-mail::message>
