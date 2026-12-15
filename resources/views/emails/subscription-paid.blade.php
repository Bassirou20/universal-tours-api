<x-mail::message>
# Nouvel abonnement payé

**{{ $agency->name }}** est passée de l'essai à un abonnement payant.

<x-mail::table>
| | |
|:--|:--|
| Agence | {{ $agency->name }} ({{ $agency->ref_prefix }}) |
| Formule | {{ \App\Services\SubscriptionService::nom($payment->plan) }} |
| Montant | {{ number_format($payment->amount, 0, ',', ' ') }} {{ $payment->currency }} |
| Durée | {{ $payment->cycle_months }} mois |
| Moyen de paiement | {{ $payment->provider }} |
| Référence | {{ $payment->reference }} |
@if($agency->next_billing_at)
| Prochaine échéance | {{ \Carbon\Carbon::parse($agency->next_billing_at)->locale('fr')->isoFormat('LL') }} |
@endif
</x-mail::table>

<x-mail::button :url="$adminUrl" color="success">
Voir les revenus
</x-mail::button>

**Hironda, notifications de la plateforme**
</x-mail::message>
