<x-mail::message>
# Bonjour{{ $membre->prenom ? ' ' . $membre->prenom : '' }},

Des dates approchent{{ $agence ? " chez **{$agence}**" : '' }}. Voici ce qu'il faut préparer.

@foreach($sortes as $s)
**{{ ucfirst($s['titre']) }}**

@foreach($s['lignes'] as $l)
- **{{ $l['nom'] }}**{{ $l['quoi'] ? ' : ' . $l['quoi'] : '' }}
@endforeach
@if($s['dePlus'] > 0)
- Et {{ $s['dePlus'] }} de plus sur la page Rappels.
@endif

@endforeach
<x-mail::button :url="$url">
Ouvrir les rappels
</x-mail::button>

Vous recevez cet e-mail quand un nouveau dossier entre dans vos rappels.

<x-mail::signature />
</x-mail::message>
