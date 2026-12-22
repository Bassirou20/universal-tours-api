<x-mail::message>
# Bonjour{{ $proprietaire->prenom ? ' ' . $proprietaire->prenom : '' }},

{!! nl2br(e($texte)) !!}

<x-mail::button :url="$url">
Ouvrir Hironda
</x-mail::button>

Ce message concerne votre agence **{{ $agence->name }}**.

<x-mail::signature />
</x-mail::message>
