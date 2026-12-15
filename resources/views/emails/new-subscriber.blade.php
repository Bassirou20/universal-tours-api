<x-mail::message>
# Nouvelle agence inscrite

**{{ $agency->name }}** vient de créer son compte et commence son essai gratuit.

<x-mail::table>
| | |
|:--|:--|
| Agence | {{ $agency->name }} |
| Préfixe | {{ $agency->ref_prefix }} |
| Formule | {{ \App\Services\SubscriptionService::nom($agency->plan) }} |
@if($createdAt)
| Inscrite le | {{ \Carbon\Carbon::parse($createdAt)->locale('fr')->isoFormat('LLL') }} |
@endif
@if($agency->trial_ends_at)
| Fin de l'essai | {{ $agency->trial_ends_at->locale('fr')->isoFormat('LL') }} |
@endif
| Responsable | {{ trim($owner->prenom . ' ' . $owner->nom) }} |
| E-mail | {{ $owner->email }} |
@if($agency->phone)
| Téléphone | {{ $agency->phone }} |
@endif
</x-mail::table>

<x-mail::button :url="$adminUrl">
Voir l'agence
</x-mail::button>

À faire : un appel de bienvenue dans les premiers jours aide l'agence à démarrer et à s'abonner avant la fin de l'essai.

**Hironda, notifications de la plateforme**
</x-mail::message>
