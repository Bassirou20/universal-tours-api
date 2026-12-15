<x-mail::message>
# Bonjour{{ $prenom ? ' ' . $prenom : '' }},

Vous avez demandé à changer le mot de passe de votre compte Hironda. Cliquez sur le bouton pour en choisir un nouveau.

<x-mail::button :url="$url">
Choisir un nouveau mot de passe
</x-mail::button>

<x-mail::panel>
Ce lien est valable **{{ $minutes }} minutes** et ne sert qu'une fois.
</x-mail::panel>

Vous n'avez rien demandé ? Ignorez cet e-mail : votre mot de passe actuel reste valable.

<x-mail::signature />

<x-mail::subcopy>
Si le bouton ne s'ouvre pas, copiez ce lien dans votre navigateur :
[{{ $url }}]({{ $url }})
</x-mail::subcopy>
</x-mail::message>
