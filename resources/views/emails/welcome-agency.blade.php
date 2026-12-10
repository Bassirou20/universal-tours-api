<x-mail::message>
# Bienvenue {{ $user->prenom }} ! 

Votre agence **{{ $agency->name }}** est officiellement créée sur Hironda.

## Vous y êtes presque

Vous bénéficiez de **{{ config('billing.trial_days') }} jours d'essai gratuit**, sans carte bancaire requise.

@if($trialEndsAt)
**Fin de l'essai :** {{ \Carbon\Carbon::parse($trialEndsAt)->locale('fr')->isoFormat('LL') }}
@endif

@unless($user->email_verified_at)
## Confirmez votre email

Pour sécuriser votre compte et débloquer toutes les fonctionnalités, confirmez votre adresse email en cliquant ci-dessous :

<x-mail::button :url="$verifyUrl" color="primary">
Confirmer mon email
</x-mail::button>
@else
Vous vous connectez avec votre compte Google : votre adresse est déjà confirmée.
@endunless

## Récap de votre agence

- **Nom :** {{ $agency->name }}
- **Préfixe :** `{{ $agency->ref_prefix }}` (utilisé sur vos références/factures)
- **Email du compte :** {{ $user->email }}
- **Espace de travail :** [{{ str_replace(['http://', 'https://'], '', $dashboardUrl) }}]({{ $dashboardUrl }})

## Pour bien commencer

Voici les 4 étapes recommandées :

1. **Personnalisez votre agence** — uploadez votre logo, choisissez vos couleurs
2. **Ajoutez vos vrais clients** — supprimez les clients de démo
3. **Créez votre 1ère réservation** — testez le flux complet
4. **Invitez votre équipe** — jusqu'à 10 utilisateurs pendant l'essai

## Besoin d'aide ?

Répondez simplement à cet email — nous lisons toutes les réponses.

À très vite,
**L'équipe Hironda**

@unless($user->email_verified_at)
<x-mail::subcopy>
Si le bouton ne fonctionne pas, copiez-collez ce lien dans votre navigateur :
[{{ $verifyUrl }}]({{ $verifyUrl }})
</x-mail::subcopy>
@endunless
</x-mail::message>
