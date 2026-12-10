<x-mail::message>
# Bonjour{{ $nomClient ? ' ' . $nomClient : '' }},

Vous pouvez suivre votre dossier **{{ $reference }}** en ligne : avancement, documents et règlement.

<x-mail::button :url="$url">
Suivre mon dossier
</x-mail::button>

Ce lien est personnel : il donne accès à votre dossier, ne le partagez pas.

{{ $agence->name }}
@if($agence->phone)
<br>{{ $agence->phone }}
@endif
</x-mail::message>
