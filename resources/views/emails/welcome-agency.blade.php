<x-mail::message>
# Bienvenue sur Hironda, {{ $user->prenom }}

Votre agence **{{ $agency->name }}** est prête. Vous profitez de **{{ config('billing.trial_days') }} jours d'essai gratuit**@if($trialEndsAt), jusqu'au **{{ \Carbon\Carbon::parse($trialEndsAt)->locale('fr')->isoFormat('LL') }}**@endif, sans carte bancaire.

@unless($user->email_verified_at)
## 1. Confirmez votre adresse e-mail

Un clic suffit. Tant qu'elle n'est pas confirmée, vous pouvez consulter l'application mais pas enregistrer de nouvelles opérations.

<x-mail::button :url="$verifyUrl">
Confirmer mon adresse
</x-mail::button>

## 2. Vos premiers pas
@else
## Vos premiers pas
@endunless

1. **Votre agence** : ajoutez votre logo, votre téléphone et votre adresse. Ils apparaîtront sur vos factures et vos devis.
2. **Vos clients** : enregistrez vos premiers clients.
3. **Une réservation** : créez-en une pour voir la facture et le suivi des paiements.
4. **Votre équipe** : invitez vos collègues, chacun avec ses propres accès.

<x-mail::panel>
**Agence :** {{ $agency->name }}<br>
**Préfixe des références :** {{ $agency->ref_prefix }}<br>
**Identifiant de connexion :** {{ $user->email }}<br>
**Adresse de l'application :** [{{ str_replace(['http://', 'https://'], '', $dashboardUrl) }}]({{ $dashboardUrl }})
</x-mail::panel>

Une question, un doute ? Répondez simplement à cet e-mail ou appelez-nous : nous vous aidons à démarrer.

<x-mail::signature />

@unless($user->email_verified_at)
<x-mail::subcopy>
Si le bouton ne s'ouvre pas, copiez ce lien dans votre navigateur :
[{{ $verifyUrl }}]({{ $verifyUrl }})
</x-mail::subcopy>
@endunless
</x-mail::message>
