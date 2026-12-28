<x-mail::message>
# Bonjour{{ $membre->prenom ? ' ' . $membre->prenom : '' }},

@if($cas === 'confiee')
{{ $auteur ?: 'Un collègue' }} vous a confié une tâche{{ $pour['noms'] ? ', avec ' . $pour['noms'] : '' }}{{ $agence ? " chez **{$agence}**" : '' }}.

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
C'est bientôt l'heure : {{ $pour['lui'] ? 'cette tâche' : "la tâche que vous avez confiée à {$pour['noms']}" }} est prévue **aujourd'hui à {{ $lignes[0]['heure'] }}**{{ $agence ? " chez **{$agence}**" : '' }}.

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

@if($pour['lui'])
Une fois faite, cochez la tâche dans l'application{{ $pour['noms'] ? " : elle sera faite aussi pour {$pour['noms']}" : '' }}.
@endif
@else
@if(count($lignes))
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
@endif

@if(count($suivies))
@if(count($lignes))
{{ count($suivies) > 1 ? 'Vous avez aussi confié ces tâches à vos collègues :' : 'Vous avez aussi confié cette tâche :' }}
@else
{{ count($suivies) > 1 ? "Ces tâches que vous avez confiées sont à faire aujourd'hui" : "Cette tâche que vous avez confiée est à faire aujourd'hui" }}{{ $agence ? " chez **{$agence}**" : '' }}.
@endif

<x-mail::table>
| Tâche | Confiée à | Pour le |
|:--|:--|--:|
@foreach($suivies as $t)
| **{{ str_replace('|', '/', $t['titre']) }}**@if($t['client'])<br>{{ str_replace('|', '/', $t['client']) }}@endif | {{ str_replace('|', '/', implode(', ', $t['personnes'])) }} | {{ $t['echeance'] }}{{ $t['heure'] ? ', ' . $t['heure'] : '' }}@if($t['retard'])<br>**En retard**@endif |
@endforeach
</x-mail::table>

@if($suiviesDePlus > 0)
Et {{ $suiviesDePlus }} de plus dans l'application.
@endif
@endif

<x-mail::button :url="$url">
Ouvrir les tâches
</x-mail::button>

Une fois cochée, une tâche n'est plus rappelée à personne.
@endif

<x-mail::signature />
</x-mail::message>
