<x-mail::message>
# Bonjour{{ $proprietaire?->prenom ? ' ' . $proprietaire->prenom : '' }},

@switch($cas)
@case('essai-bientot-fini')
@if($jours === 0)
L'essai gratuit de **{{ $agence->name }}** se termine **aujourd'hui**.
@elseif($jours === 1)
L'essai gratuit de **{{ $agence->name }}** se termine **demain**, le {{ $finEssai }}.
@else
L'essai gratuit de **{{ $agence->name }}** se termine le **{{ $finEssai }}**@if($joursRestants), dans {{ $joursRestants }} jour{{ $joursRestants > 1 ? 's' : '' }}@endif.
@endif

Pour continuer sans interruption, choisissez votre formule avant cette date. Vos clients, réservations et factures sont conservés tels quels.

<x-mail::panel>
@foreach($formules as $f)
{{ $f }}<br>
@endforeach
</x-mail::panel>

<x-mail::button :url="$abonnementUrl">
Choisir ma formule
</x-mail::button>
@break

@case('essai-termine')
L'essai gratuit de **{{ $agence->name }}** s'est terminé le **{{ $finEssai }}**.

Vos données sont conservées : clients, réservations, factures et paiements. Choisissez votre formule pour retrouver l'accès complet à l'application.

<x-mail::panel>
@foreach($formules as $f)
{{ $f }}<br>
@endforeach
</x-mail::panel>

<x-mail::button :url="$abonnementUrl">
Choisir ma formule
</x-mail::button>
@break

@case('echeance')
@if($jours === 0)
L'abonnement **{{ $formule }}** de **{{ $agence->name }}** se termine **aujourd'hui**.
@elseif($jours === 1)
L'abonnement **{{ $formule }}** de **{{ $agence->name }}** se termine **demain**, le {{ $echeance }}.
@else
L'abonnement **{{ $formule }}** de **{{ $agence->name }}** se termine le **{{ $echeance }}**{{ $jours ? ", dans {$jours} jours" : '' }}.
@endif

Prolongez-le dès maintenant pour que votre équipe continue à travailler sans interruption. Le paiement se fait en quelques minutes depuis l'application.

<x-mail::panel>
Sans paiement, votre équipe peut encore travailler jusqu'au **{{ $suspensionLe }}**. Après cette date, le compte est suspendu. Vos données restent gardées.
</x-mail::panel>

<x-mail::button :url="$abonnementUrl">
Prolonger mon abonnement
</x-mail::button>
@break

@case('retard')
L'abonnement **{{ $formule }}** de **{{ $agence->name }}** est arrivé à échéance le **{{ $echeance }}** et n'a pas encore été renouvelé.

<x-mail::panel>
Sans paiement d'ici le **{{ $suspensionLe }}**, le compte sera suspendu : votre équipe ne pourra plus se connecter.
</x-mail::panel>

<x-mail::button :url="$abonnementUrl">
Régler mon abonnement
</x-mail::button>
@break

@case('suspendu')
Faute de paiement, le compte Hironda de **{{ $agence->name }}** est suspendu depuis aujourd'hui. Votre équipe ne peut plus se connecter.

Vos données sont conservées. Dès le paiement reçu, l'accès est rétabli immédiatement.

<x-mail::button :url="$abonnementUrl">
Réactiver mon compte
</x-mail::button>
@break

@default
Merci ! Nous avons bien reçu le paiement de l'abonnement de **{{ $agence->name }}**.@if($test) (Paiement de test : aucun argent n'a été encaissé.)@endif

<x-mail::table>
| Reçu de paiement | |
|:--|--:|
| Formule | {{ $formule }} |
| Montant payé | **{{ $montant }}** |
| Payé le | {{ $debut }} |
| Durée | {{ $paiement->cycle_months }} mois |
| Abonnement actif jusqu'au | {{ $echeance }} |
| Référence | {{ $paiement->reference }} |
</x-mail::table>

Gardez cet e-mail : il vaut reçu. Vous retrouvez aussi l'historique de vos paiements dans l'application.

<x-mail::button :url="$abonnementUrl">
Voir mon abonnement
</x-mail::button>
@endswitch

Une question sur votre abonnement ? Répondez à cet e-mail ou appelez-nous.

<x-mail::signature />
</x-mail::message>
