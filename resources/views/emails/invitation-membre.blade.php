<x-mail::message>
# Bonjour{{ $membre->prenom ? ' ' . $membre->prenom : '' }},

@if($cas === 'invitation')
{{ $nomAuteur ?: "L'administrateur" }} vous a ajouté à l'équipe de **{{ $agence->name }}** sur Hironda, le logiciel de gestion de l'agence (réservations, clients, factures, paiements).

Pour commencer, choisissez votre mot de passe :
@else
{{ $nomAuteur ?: "Un responsable de l'agence" }} a réinitialisé le mot de passe de votre compte Hironda chez **{{ $agence->name }}**. L'ancien ne fonctionne plus.

Choisissez votre nouveau mot de passe :
@endif

<x-mail::button :url="$url">
Choisir mon mot de passe
</x-mail::button>

<x-mail::panel>
**Agence :** {{ $agence->name }}<br>
**Votre identifiant :** {{ $membre->email }}<br>
**Votre rôle :** {{ $role }}<br>
**Page de connexion :** [{{ str_replace(['http://', 'https://'], '', $connexion) }}]({{ $connexion }})
</x-mail::panel>

Ce lien est valable **3 jours** et ne sert qu'une fois. Passé ce délai, utilisez « Mot de passe oublié » sur la page de connexion.

@if($cas === 'invitation')
Si l'on vous a déjà remis un mot de passe provisoire, vous pouvez aussi l'utiliser : l'application vous demandera d'en choisir un nouveau.
@else
Si c'est inattendu, prévenez le responsable de votre agence.
@endif

<x-mail::signature />

<x-mail::subcopy>
Si le bouton ne s'ouvre pas, copiez ce lien dans votre navigateur :
[{{ $url }}]({{ $url }})
</x-mail::subcopy>
</x-mail::message>
