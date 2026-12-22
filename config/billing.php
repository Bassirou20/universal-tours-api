<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Devise de facturation
    |--------------------------------------------------------------------------
    */
    'currency' => env('BILLING_CURRENCY', 'XOF'),

    /*
    |--------------------------------------------------------------------------
    | Tarifs des formules (montant mensuel en devise de facturation)
    |--------------------------------------------------------------------------
    |
    | Quatre formules depuis le 2026-12-18 : Basic (clé « standard », gardée
    | pour les agences et paiements existants), Pro, Premium et Entreprise.
    | enterprise = null → sur devis (pas de paiement en ligne). Ces montants sont la source de vérité côté backend (checkout,
    | webhook). Le front les affiche aussi : src/lib/formules.ts, à garder
    | alignés.
    */
    'plans' => [
        'standard'   => (int) env('BILLING_PRICE_STANDARD', 15800),
        'pro'        => (int) env('BILLING_PRICE_PRO', 28950),
        'premium'    => (int) env('BILLING_PRICE_PREMIUM', 45900),
        'enterprise' => null, // sur devis
    ],

    /*
    |--------------------------------------------------------------------------
    | Durée de l'essai gratuit (en jours)
    |--------------------------------------------------------------------------
    |
    | Donnée à chaque nouvelle agence (inscription, ou création par la
    | plateforme en formule Essai). Le site affiche la même durée :
    | src/lib/essai.ts (JOURS_ESSAI) côté front, à garder alignés.
    */
    'trial_days' => 20,

    /*
    |--------------------------------------------------------------------------
    | Limites & modules par formule
    |--------------------------------------------------------------------------
    |
    | Source de vérité de l'enforcement « accès selon la formule » :
    |   - max_users : nombre maximum d'utilisateurs ACTIFS (null = illimité).
    |                 Aligné sur la page Tarifs (Basic 1, Pro 5, Premium 10,
    |                 Entreprise ∞). Une agence déjà au-delà garde ses comptes,
    |                 mais ne peut plus en ajouter.
    |   - modules   : modules premium débloqués par la formule. Gating appliqué
    |                 via le middleware `plan:<module>` (cf EnsurePlanFeature).
    |
    | Modules connus :
    |   - suppliers_expenses : « Fournisseurs & dépenses » (toutes les formules).
    |   - dossiers           : dossiers client (regrouper les achats d'un client,
    |                          facture unique du dossier). Pro et plus.
    |   - suivi_client       : lien de suivi envoyé au client (et ce qui passe
    |                          par lui : documents remis, justificatifs, pièces).
    |                          Pro et plus. Sans lui, les liens déjà envoyés
    |                          répondent « plus actif ».
    | L'essai donne tout, pour que l'agence voie la formule Pro avant de choisir.
    | Le site lit les mêmes noms de modules (useAgency().hasModule).
    |
    | Une formule inconnue retombe sur 'inconnue' (le plus restrictif) :
    | « fail closed » plutôt que tout débloquer.
    */
    'limits' => [
        'trial'      => ['max_users' => 10,   'modules' => ['suppliers_expenses', 'dossiers', 'suivi_client']],
        'inconnue'   => ['max_users' => 1,    'modules' => []],
        'standard'   => ['max_users' => 1,    'modules' => ['suppliers_expenses']],
        'pro'        => ['max_users' => 5,    'modules' => ['suppliers_expenses', 'dossiers', 'suivi_client']],
        'premium'    => ['max_users' => 10,   'modules' => ['suppliers_expenses', 'dossiers', 'suivi_client']],
        'enterprise' => ['max_users' => null, 'modules' => ['suppliers_expenses', 'dossiers', 'suivi_client']],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cycle de facturation
    |--------------------------------------------------------------------------
    |
    | Durée d'un cycle payé, en mois. Le modèle est "prépayé" : chaque paiement
    | confirmé prolonge next_billing_at de ce nombre de mois.
    */
    'cycle_months' => (int) env('BILLING_CYCLE_MONTHS', 1),

    /*
    |--------------------------------------------------------------------------
    | Rappels & grâce
    |--------------------------------------------------------------------------
    |
    | reminder_days  : n'est plus utilisé. Les rappels partent 5 jours avant la
    |                  fin, la veille et le jour même (subscriptions:scan).
    | grace_days     : jours de tolérance après échéance avant suspension
    |                  (active → past_due immédiatement, past_due → suspended
    |                   après grace_days).
    */
    'reminder_days' => (int) env('BILLING_REMINDER_DAYS', 3),
    'grace_days'    => (int) env('BILLING_GRACE_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Fournisseur de paiement
    |--------------------------------------------------------------------------
    | fake     → local uniquement : écran « Paiement de test » où l'on choisit
    |            de simuler la réussite ou l'échec. Refusé en production.
    | paydunya → production (Wave, Orange Money, carte). Nécessite les clés.
    |
    | Passe à 'paydunya' en production via BILLING_PROVIDER=paydunya.
    */
    'provider' => env('BILLING_PROVIDER', 'fake'),

    /*
    |--------------------------------------------------------------------------
    | URL de retour (front) après paiement
    |--------------------------------------------------------------------------
    */
    'return_url' => env('APP_FRONTEND_URL', 'http://localhost:5173') . '/agency/abonnement',
];
