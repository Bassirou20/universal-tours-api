<x-mail::message :agence="$expediteur">
# Bonjour{{ $nomClient ? ' ' . $nomClient : '' }},

{{ $expediteur['nom'] }} vous donne accès au suivi en ligne de votre dossier **{{ $reference }}**.

Vous y trouverez à tout moment :

- l'avancement de votre dossier ;
- vos documents (billets, factures, reçus) ;
- ce qui est déjà réglé et ce qui reste à payer.

<x-mail::button :url="$url">
Suivre mon dossier
</x-mail::button>

Ce lien est personnel : il ouvre votre dossier sans mot de passe. Ne le transférez pas.

Une question ? Répondez simplement à cet e-mail, votre agence vous lira.

<x-mail::signature-agence :agence="$expediteur" />

<x-mail::subcopy>
Si le bouton ne s'ouvre pas, copiez ce lien dans votre navigateur :
[{{ $url }}]({{ $url }})
</x-mail::subcopy>
</x-mail::message>
