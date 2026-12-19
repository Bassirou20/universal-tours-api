<x-mail::message>
# Bonjour {{ $demande->nom }},

Voici la démo d'Hironda que vous avez demandée. En {{ $duree }}, une voix vous guide dans toute l'application, de la connexion à la déconnexion.

<x-mail::button :url="$url">
Voir la démo
</x-mail::button>

Sous la vidéo, vous pouvez aller directement à une partie : réservations, visas, factures, paiements.

Ce lien vous est réservé et reste ouvert {{ $jours }} jours.

Envie d'essayer avec vos propres clients ? [Créez votre agence]({{ $essai }}) : {{ config('billing.trial_days') }} jours gratuits, sans carte bancaire.

Une question ? Répondez simplement à cet e-mail ou appelez-nous.

<x-mail::signature />

<x-mail::subcopy>
Si le bouton ne s'ouvre pas, copiez ce lien dans votre navigateur :
[{{ $url }}]({{ $url }})

Vous n'avez rien demandé ? Ignorez cet e-mail.
</x-mail::subcopy>
</x-mail::message>
