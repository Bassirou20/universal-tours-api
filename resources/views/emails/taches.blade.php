<x-mail::message>
# Bonjour{{ $membre->prenom ? ' ' . $membre->prenom : '' }},

@if($cas === 'confiee')
{{ $auteur ?: 'Un collègue' }} vous a confié une tâche{{ $agence ? " chez **{$agence}**" : '' }}.

<x-mail::panel>
**{{ $lignes[0]['titre'] }}**<br>
@if($lignes[0]['echeance'])
À faire pour le **{{ $lignes[0]['echeance'] }}{{ $lignes[0]['heure'] ? ' à ' . $lignes[0]['heure'] : '' }}**<br>
@else
Sans date limite<br>
@endif
@if($lignes[0]['client'])
Client : {{ $lignes[0]['client'] }}<br>
@endif
@if($lignes[0]['note'])
<br>{{ $lignes[0]['note'] }}
@endif
</x-mail::panel>

<x-mail::button :url="$url">
Voir la tâche
</x-mail::button>
@elseif($cas === 'heure')
C'est bientôt l'heure : cette tâche est prévue **aujourd'hui à {{ $lignes[0]['heure'] }}**{{ $agence ? " chez **{$agence}**" : '' }}.

<x-mail::panel>
**{{ $lignes[0]['titre'] }}**<br>
@if($lignes[0]['client'])
Client : {{ $lignes[0]['client'] }}<br>
@endif
@if($lignes[0]['note'])
<br>{{ $lignes[0]['note'] }}
@endif
</x-mail::panel>

<x-mail::button :url="$url">
Voir la tâche
</x-mail::button>

Une fois faite, cochez la tâche dans l'application.
@else
Voici ce qui vous attend aujourd'hui{{ $agence ? " chez **{$agence}**" : '' }}.

<x-mail::table>
| Tâche | Pour le |
|:--|--:|
@foreach($lignes as $t)
| **{{ str_replace('|', '/', $t['titre']) }}**@if($t['client'])<br>{{ str_replace('|', '/', $t['client']) }}@endif | {{ $t['echeance'] }}{{ $t['heure'] ? ', ' . $t['heure'] : '' }}@if($t['retard'])<br>**En retard**@endif |
@endforeach
</x-mail::table>

@if($dePlus > 0)
Et {{ $dePlus }} de plus dans l'application.
@endif

<x-mail::button :url="$url">
Ouvrir mes tâches
</x-mail::button>

Une fois faite, cochez la tâche : elle ne vous sera plus rappelée.
@endif

<x-mail::signature />
</x-mail::message>
