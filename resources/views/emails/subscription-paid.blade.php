<x-mail::message>
# Nouvel abonnement payé

Une agence vient de convertir son essai en **abonnement payant**.

## Agence

- **Nom :** {{ $agency->name }}
- **Préfixe :** `{{ $agency->ref_prefix }}`

## Paiement

- **Formule :** {{ \App\Services\SubscriptionService::nom($payment->plan) }}
- **Montant :** {{ number_format($payment->amount, 0, ',', ' ') }} {{ $payment->currency }}
- **Cycle :** {{ $payment->cycle_months }} mois
- **Fournisseur :** {{ $payment->provider }}
- **Référence :** `{{ $payment->reference }}`
@if($agency->next_billing_at)
- **Prochaine échéance :** {{ \Carbon\Carbon::parse($agency->next_billing_at)->locale('fr')->isoFormat('LL') }}
@endif

<x-mail::button :url="$adminUrl" color="success">
Voir les revenus
</x-mail::button>

**Hironda — Notifications plateforme**
</x-mail::message>
