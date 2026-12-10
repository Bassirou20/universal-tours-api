<x-mail::message>
# Nouvelle agence inscrite

Une nouvelle agence vient de créer son compte sur Hironda.

## Détails de l'agence

- **Nom :** {{ $agency->name }}
- **Préfixe :** `{{ $agency->ref_prefix }}`
- **Formule :** {{ \App\Services\SubscriptionService::nom($agency->plan) }} ({{ $agency->status }})
@if($createdAt)
- **Inscrite le :** {{ \Carbon\Carbon::parse($createdAt)->locale('fr')->isoFormat('LLL') }}
@endif

## Propriétaire

- **Nom :** {{ $owner->prenom }} {{ $owner->nom }}
- **Email :** {{ $owner->email }}
@if($agency->phone)
- **Téléphone :** {{ $agency->phone }}
@endif

<x-mail::button :url="$adminUrl" color="primary">
Voir dans l'admin
</x-mail::button>

À surveiller : conversion de l'essai en abonnement payant d'ici la fin de la période d'essai.

**Hironda — Notifications plateforme**
</x-mail::message>
