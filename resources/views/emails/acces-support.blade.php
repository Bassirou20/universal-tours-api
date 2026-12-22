<x-mail::message>
# Bonjour{{ $destinataire->prenom ? ' ' . $destinataire->prenom : '' }},

@if($cas === 'demande')
{{ $demandeur ? "{$demandeur}, de l'équipe Hironda," : "L'équipe Hironda" }} demande à entrer dans **{{ $agence }}** pour y régler un problème.

<x-mail::panel>
**Pourquoi :** {{ $acces->motif }}<br>
**Pendant :** {{ $duree }} à partir de votre accord
</x-mail::panel>

Sans votre accord, personne de l'équipe Hironda ne peut ouvrir votre agence. Vous pouvez mettre fin à l'accès à tout moment, et chaque action faite pendant l'accès reste dans le journal d'activité.

<x-mail::button :url="$url">
Répondre à la demande
</x-mail::button>

Sans réponse, la demande ne vaut plus rien après 48 heures.
@elseif($cas === 'accordee')
{{ $decideur ?: 'Le propriétaire' }} vous a ouvert **{{ $agence }}** jusqu'au **{{ $jusqua }}**.

<x-mail::button :url="$url">
Entrer dans l'agence
</x-mail::button>
@else
{{ $decideur ?: 'Le propriétaire' }} n'a pas accepté votre demande d'accès à **{{ $agence }}**.
@if($acces->reponse)

<x-mail::panel>
{{ $acces->reponse }}
</x-mail::panel>
@endif
@endif

<x-mail::signature />
</x-mail::message>
