<x-mail::message>
# Bonjour{{ $user->prenom ? ' ' . $user->prenom : '' }},

Voici le lien demandé pour confirmer votre adresse **{{ $user->email }}**.

<x-mail::button :url="$url">
Confirmer mon adresse
</x-mail::button>

Une fois l'adresse confirmée, vous pouvez enregistrer vos opérations dans Hironda sans restriction.

Vous n'avez rien demandé ? Ignorez cet e-mail.

<x-mail::signature />

<x-mail::subcopy>
Si le bouton ne s'ouvre pas, copiez ce lien dans votre navigateur :
[{{ $url }}]({{ $url }})
</x-mail::subcopy>
</x-mail::message>
