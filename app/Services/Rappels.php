<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Cotation;
use App\Models\DemandeVisa;
use App\Models\DepartPrestation;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\VoyageDepart;
use App\Observers\PaiementObserver;
use App\Support\FactureFilters;
use App\Support\SuiviPar;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Rappels avant les départs, calculés sur l'agence courante (scope Tenant), sans IA :
 *
 *  - reste      : départ dans 7 jours ou moins avec un reste à payer (factures actives) ;
 *  - passeports : départ dans 90 jours, passeport valable moins de 6 mois après le retour
 *                 (après le départ si le retour n'est pas connu) ;
 *  - devis      : réservation encore en attente, départ dans 15 jours ou moins ;
 *  - visas      : visa pas encore décidé, départ dans 15 jours ou moins ;
 *  - prestations : départ dans 30 jours avec des prestations pas encore réservées, ou option
 *                 d'un fournisseur qui se termine dans 3 jours ou moins (ou déjà terminée) ;
 *  - cotations  : proposition envoyée sans réponse depuis 3 jours ou plus, encore valable ;
 *  - echeances  : paiement en plusieurs fois, une échéance pas payée qui tombe dans 7 jours
 *                 ou moins, ou déjà passée (l'agence prévient le client, rien ne part seul) ;
 *  - relancer   : clients partis l'an dernier dans les 30 prochains jours de l'année, sans
 *                 nouvelle vente depuis 90 jours (Omra, Hajj, Magal, Tabaski, vacances
 *                 reviennent ainsi d'elles-mêmes, sans calendrier à tenir).
 *
 * Rien n'est enregistré : la page et la notification du jour recalculent tout.
 * Jamais de numéro de passeport, seulement sa date de fin.
 */
class Rappels
{
    public const JOURS_RESTE = 7;
    public const JOURS_PASSEPORT = 90;
    public const MOIS_VALIDITE = 6;
    public const JOURS_DEVIS = 15;
    public const JOURS_VISA = 15;
    public const JOURS_ECHEANCE = 7;
    public const JOURS_PRESTATIONS = 30;
    public const JOURS_OPTION = 3;
    public const JOURS_COTATION = Cotation::JOURS_RELANCE;
    public const FENETRE_RELANCE = 30;
    public const JOURS_SANS_VENTE = 90;

    /** Catégories de la notification quotidienne ; « relancer » part le lundi. */
    public const URGENTS = ['reste', 'echeances', 'prestations', 'passeports', 'devis', 'visas', 'cotations'];

    private const LIMITE = 500;
    private const LIMITE_RELANCE = 100;

    private const STATUTS_VISA = [
        DemandeVisa::STATUT_CONSTITUTION  => 'Pièces en cours',
        DemandeVisa::STATUT_DEPOSE        => 'Déposé, en attente',
        DemandeVisa::STATUT_EN_TRAITEMENT => 'En traitement',
    ];

    public static function tout(?Carbon $jour = null): array
    {
        return self::urgents($jour) + ['relancer' => self::relancer($jour)];
    }

    /** Les catégories de la notification quotidienne, sans « relancer » (moins de requêtes). */
    public static function urgents(?Carbon $jour = null): array
    {
        $aujourdhui = ($jour ?? now())->copy()->startOfDay();
        $proches = self::voyagesEntre($aujourdhui, $aujourdhui->copy()->addDays(self::JOURS_PASSEPORT));

        return [
            'reste'      => self::reste($proches, $aujourdhui),
            'echeances'  => self::echeances($aujourdhui),
            'prestations' => self::prestations($aujourdhui),
            'passeports' => self::passeports($proches),
            'devis'      => self::devis($proches, $aujourdhui),
            'visas'      => self::visas($proches, $aujourdhui),
            'cotations'  => self::cotations($aujourdhui),
        ];
    }

    public static function relancer(?Carbon $jour = null): array
    {
        return self::aRelancer(($jour ?? now())->copy()->startOfDay());
    }

    public static function regles(): array
    {
        return [
            'jours_reste' => self::JOURS_RESTE, 'jours_passeport' => self::JOURS_PASSEPORT,
            'mois_validite' => self::MOIS_VALIDITE, 'jours_devis' => self::JOURS_DEVIS,
            'jours_visa' => self::JOURS_VISA, 'jours_echeance' => self::JOURS_ECHEANCE, 'fenetre_relance' => self::FENETRE_RELANCE,
            'jours_cotation' => self::JOURS_COTATION,
            'jours_prestations' => self::JOURS_PRESTATIONS, 'jours_option' => self::JOURS_OPTION,
            'jours_sans_vente' => self::JOURS_SANS_VENTE,
        ];
    }

    // ── Règles ──────────────────────────────────────────────────────────────

    private static function reste(Collection $voyages, Carbon $aujourdhui): array
    {
        $limite = $aujourdhui->copy()->addDays(self::JOURS_RESTE)->toDateString();

        return $voyages
            ->filter(fn ($v) => $v['date'] <= $limite && $v['reste'] > 0.5)
            ->map(fn ($v) => self::item($v, ['cle' => "reste:{$v['cle']}", 'montant' => round($v['reste'], 2)]))
            ->values()->all();
    }

    /**
     * Une ligne par facture : ses échéances pas payées jusqu'à dans 7 jours, retards compris.
     * La facture d'un dossier compte pour tous ses achats ; ses lignes ne sont jamais relancées.
     */
    private static function echeances(Carbon $aujourdhui): array
    {
        $limite = $aujourdhui->copy()->addDays(self::JOURS_ECHEANCE)->toDateString();
        $client = fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom', 'telephone', 'passeport_expiration');

        return Facture::query()
            ->whereNull('factures.groupe_id')->whereNotIn('factures.statut', FactureFilters::INACTIVES)
            ->whereHas('echeances', fn ($q) => $q->where('date_echeance', '<=', $limite))
            ->select('factures.*')->selectRaw(FactureFilters::SQL_PAYE . ' as paye_calc')
            ->with(['echeances', 'reservation.client' => $client, 'demandeVisa.client' => $client, 'inscription.client' => $client,
                'inscription.depart.voyage', 'dossier.client' => $client])
            ->limit(self::LIMITE)->get()
            ->map(function (Facture $f) use ($aujourdhui, $limite) {
                $dues = collect(Echeancier::etats($f, (float) $f->paye_calc, $aujourdhui))
                    ->filter(fn ($e) => $e['etat'] !== 'payee' && $e['date'] <= $limite)->values();
                if ($dues->isEmpty()) {
                    return null;
                }
                $premiere = $dues->first();
                $retard = $dues->where('etat', 'en_retard');
                [, $url, $objet] = PaiementObserver::contexte($f);

                return [
                    'source' => 'facture', 'id' => $f->id, 'url' => $url, 'reference' => $f->numero,
                    'type' => 'echeance', 'date' => $premiere['date'], 'retour' => null,
                    'detail' => $objet ?: 'Facture ' . $f->numero, 'trajet' => null,
                    ...self::client($f->clientPayeur()),
                    'cle'        => "echeance:{$f->id}:{$premiere['date']}",
                    'facture_id' => $f->id,
                    'montant'    => round((float) $dues->sum('reste'), 2),
                    'nombre'     => $dues->count(),
                    'libelle'    => $premiere['libelle'],
                    'en_retard'  => $retard->isNotEmpty(),
                    'retard'     => (int) $retard->max('retard'),
                ];
            })
            ->filter()
            ->sortBy([['en_retard', 'desc'], ['date', 'asc'], ['cle', 'asc']])
            ->values()->all();
    }

    /**
     * Une ligne par départ : ce qu'il reste à réserver chez les fournisseurs. Un départ sans
     * inscrit n'est rappelé que pour une option qui se termine ; un voyage sur mesure sans
     * personne (inscription annulée), jamais.
     */
    private static function prestations(Carbon $aujourdhui): array
    {
        $proche = $aujourdhui->copy()->addDays(self::JOURS_PRESTATIONS)->toDateString();
        $option = $aujourdhui->copy()->addDays(self::JOURS_OPTION)->toDateString();
        $aFaire = fn ($q) => $q->actives()->where('depart_prestations.statut', '!=', DepartPrestation::RESERVEE);
        $inscrits = fn ($q) => $q->where('statut', Inscription::INSCRIT);

        return VoyageDepart::query()
            ->where('statut', '!=', VoyageDepart::ANNULE)->where('date_depart', '>=', $aujourdhui->toDateString())
            ->whereHas('prestations', $aFaire)
            ->where(fn ($w) => $w
                ->where(fn ($d) => $d->where('date_depart', '<=', $proche)->whereHas('inscriptions', $inscrits))
                ->orWhere(fn ($d) => $d->whereHas('prestations', fn ($p) => $aFaire($p)->where('option_jusqu_au', '<=', $option))
                    ->where(fn ($v) => $v->whereHas('voyage', fn ($x) => $x->where('sur_mesure', false))->orWhereHas('inscriptions', $inscrits))))
            ->with(['voyage', 'prestations' => fn ($q) => $q->actives()])
            ->orderBy('date_depart')->orderBy('id')->limit(self::LIMITE)->get()
            ->map(function (VoyageDepart $d) use ($aujourdhui, $option) {
                $restent = $d->prestations->where('statut', '!=', DepartPrestation::RESERVEE);
                $fin = $restent->map(fn ($p) => $p->option_jusqu_au?->toDateString())->filter(fn ($x) => $x && $x <= $option)->min();

                return [
                    'source' => 'depart', 'id' => $d->id, 'url' => "/departs/{$d->id}?onglet=prestations", 'reference' => null,
                    'type' => 'prestations', 'date' => $d->date_depart->toDateString(), 'retour' => $d->date_retour?->toDateString(),
                    'detail' => $d->voyage?->nom ?? 'Voyage', 'trajet' => null,
                    ...self::client(null),
                    // Une option qui arrive à sa fin prévient de nouveau
                    'cle'           => "prestations:{$d->id}" . ($fin ? ":option:{$fin}" : ''),
                    'nombre'        => $restent->count(),
                    'total'         => $d->prestations->count(),
                    'option'        => $fin,
                    'option_passee' => $fin !== null && $fin < $aujourdhui->toDateString(),
                ];
            })
            ->values()->all();
    }

    /** Propositions envoyées depuis 3 jours ou plus, sans réponse, encore valables. */
    private static function cotations(Carbon $aujourdhui): array
    {
        $limite = $aujourdhui->copy()->subDays(self::JOURS_COTATION)->endOfDay();

        return Cotation::query()
            ->where('statut', 'envoyee')->whereNull('inscription_id')->whereNull('reservation_id')
            ->whereNotNull('envoyee_le')->where('envoyee_le', '<=', $limite)
            // Une tâche « Relancer » existe déjà : pas deux fois la même chose à faire
            ->whereNotIn('id', \App\Models\Tache::query()->where('auto_type', 'relance_cotation')->whereNotNull('sujet_id')->select('sujet_id'))
            ->where(fn ($w) => $w->whereNull('valide_jusqu_au')->orWhereDate('valide_jusqu_au', '>=', $aujourdhui->toDateString()))
            ->with(['client' => fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom', 'telephone', 'passeport_expiration'), 'lien'])
            ->orderBy('envoyee_le')->limit(self::LIMITE)->get()
            ->map(fn (Cotation $c) => [
                'source' => 'cotation', 'id' => $c->id, 'url' => "/devis/{$c->id}", 'reference' => $c->reference,
                'type' => 'cotation', 'date' => $c->envoyee_le->toDateString(), 'retour' => null,
                'detail' => $c->titre, 'trajet' => null,
                ...self::client($c->client),
                'cle'        => "cotation:{$c->id}",
                'montant'    => round((float) $c->prix_total, 2),
                'jours'      => (int) $c->envoyee_le->copy()->startOfDay()->diffInDays($aujourdhui),
                'expiration' => $c->valide_jusqu_au?->toDateString(),
                'lien'       => $c->lien?->url(),
            ])
            ->values()->all();
    }

    private static function passeports(Collection $voyages): array
    {
        $vus = [];
        $items = [];
        foreach ($voyages as $v) {
            $fin = Carbon::parse($v['retour'] ?? $v['date'])->addMonthsNoOverflow(self::MOIS_VALIDITE)->toDateString();
            foreach ($v['personnes'] as $p) {
                if (! $p['expiration'] || $p['expiration'] >= $fin) {
                    continue;
                }
                // Une personne vue sur deux dossiers (réservation et visa) : un seul rappel
                $cle = mb_strtolower(preg_replace('/\s+/', ' ', trim($p['nom']))) . '|' . $p['expiration'];
                if (isset($vus[$cle])) {
                    continue;
                }
                $vus[$cle] = true;
                $items[] = self::item($v, [
                    'cle'        => 'passeport:' . sha1($cle),
                    'personne'   => $p['nom'],
                    'expiration' => $p['expiration'],
                    'expire_avant_depart' => $p['expiration'] < $v['date'],
                    'apres'      => $v['retour'] ? 'retour' : 'depart',
                ]);
            }
        }

        return $items;
    }

    private static function devis(Collection $voyages, Carbon $aujourdhui): array
    {
        $limite = $aujourdhui->copy()->addDays(self::JOURS_DEVIS)->toDateString();

        return $voyages
            ->filter(fn ($v) => $v['source'] === 'reservation' && $v['statut'] === Reservation::STATUT_EN_ATTENTE && $v['date'] <= $limite)
            ->map(fn ($v) => self::item($v, ['cle' => "devis:{$v['cle']}"]))
            ->values()->all();
    }

    private static function visas(Collection $voyages, Carbon $aujourdhui): array
    {
        $limite = $aujourdhui->copy()->addDays(self::JOURS_VISA)->toDateString();

        return $voyages
            ->filter(fn ($v) => $v['source'] === 'visa' && isset(self::STATUTS_VISA[$v['statut']]) && $v['date'] <= $limite)
            ->map(fn ($v) => self::item($v, ['cle' => "visa:{$v['cle']}", 'etape' => self::STATUTS_VISA[$v['statut']]]))
            ->values()->all();
    }

    /** Clients partis il y a un an, dans les jours qui viennent, et sans vente récente. */
    private static function aRelancer(Carbon $aujourdhui): array
    {
        $de = $aujourdhui->copy()->subYearNoOverflow();
        $voyages = self::voyagesEntre($de, $de->copy()->addDays(self::FENETRE_RELANCE), false)
            ->filter(fn ($v) => $v['client_id']);
        if ($voyages->isEmpty()) {
            return [];
        }

        // Déjà revenu : une vente récente, ou un voyage récent ou à venir
        $ids = $voyages->pluck('client_id')->unique()->values()->all();
        $depuis = $aujourdhui->copy()->subDays(self::JOURS_SANS_VENTE);
        $jour = $depuis->toDateString();
        $actifs = collect()
            ->merge(Reservation::query()->whereIn('client_id', $ids)->where('statut', '!=', Reservation::STATUT_ANNULE)
                ->where(fn ($w) => $w->where('created_at', '>=', $depuis)
                    ->orWhere('date_depart', '>=', $jour)
                    ->orWhereHas('flightDetails', fn ($d) => $d->where('date_depart', '>=', $jour))
                    ->orWhereHas('hotelDetails', fn ($d) => $d->where('date_arrivee', '>=', $jour))
                    ->orWhereHas('carDetails', fn ($d) => $d->where('date_prise', '>=', $jour)))
                ->pluck('client_id'))
            ->merge(Inscription::query()->whereIn('client_id', $ids)->where('statut', '!=', Inscription::ANNULEE)
                ->where(fn ($w) => $w->where('created_at', '>=', $depuis)
                    ->orWhereHas('depart', fn ($d) => $d->where('date_depart', '>=', $jour)))
                ->pluck('client_id'))
            ->merge(DemandeVisa::query()->whereIn('client_id', $ids)->where('statut', '!=', DemandeVisa::STATUT_ANNULE)
                ->where(fn ($w) => $w->where('created_at', '>=', $depuis)->orWhere('date_voyage', '>=', $jour))
                ->pluck('client_id'))
            ->flip();

        return $voyages
            ->reject(fn ($v) => $actifs->has($v['client_id']))
            ->sortBy('date')
            ->unique('client_id')
            ->take(self::LIMITE_RELANCE)
            ->map(fn ($v) => self::item($v, ['cle' => "relance:{$v['client_id']}", 'client_url' => "/clients/{$v['client_id']}", 'suivi_par' => $v['suivi_par']]))
            ->values()->all();
    }

    // ── Voyages des trois sources, mis à la même forme ──────────────────────

    /**
     * Réservations (vol, hôtel, voiture), inscriptions à un départ et demandes de visa dont
     * le départ tombe entre deux dates, triés par date.
     */
    private static function voyagesEntre(Carbon $debut, Carbon $fin, bool $avecReste = true): Collection
    {
        $de = $debut->toDateString();
        $a = $fin->toDateString();
        $client = fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom', 'telephone', 'passeport_expiration');

        $reservations = Reservation::query()
            ->select('reservations.*')
            ->when($avecReste, fn ($q) => $q->selectRaw(FactureFilters::sqlResteDe('reservation_id', 'reservations.id') . ' as reste_calc'))
            ->with(['client' => $client, 'flightDetails', 'hotelDetails', 'carDetails'])
            ->where('statut', '!=', Reservation::STATUT_ANNULE)
            ->where(fn ($w) => $w
                ->whereHas('flightDetails', fn ($d) => $d->whereBetween('date_depart', [$de, $a]))
                ->orWhereHas('hotelDetails', fn ($d) => $d->whereBetween('date_arrivee', [$de, $a]))
                ->orWhereHas('carDetails', fn ($d) => $d->whereBetween('date_prise', [$de, $a]))
                ->orWhereBetween('date_depart', [$de, $a]))
            ->limit(self::LIMITE)->get()
            ->map(fn (Reservation $r) => self::depuisReservation($r));

        $inscriptions = Inscription::query()
            ->select('inscriptions.*')
            ->when($avecReste, fn ($q) => $q->selectRaw(FactureFilters::sqlResteDe('inscription_id', 'inscriptions.id') . ' as reste_calc'))
            ->with(['client' => fn ($q) => $client($q)->addSelect('date_naissance', 'passeport_numero'), 'depart.voyage', 'voyageurs', 'lignes'])
            ->where('statut', Inscription::INSCRIT)
            ->whereHas('depart', fn ($d) => $d->whereBetween('date_depart', [$de, $a])->where('statut', '!=', VoyageDepart::ANNULE))
            ->limit(self::LIMITE)->get()
            ->map(fn (Inscription $i) => [
                'suivi_par' => SuiviPar::id($i),
                'source' => 'inscription', 'id' => $i->id, 'cle' => "inscription:{$i->id}", 'url' => "/inscriptions/{$i->id}",
                'reference' => $i->reference, 'statut' => $i->statut, 'type' => 'voyage',
                'date' => $i->depart?->date_depart?->toDateString(), 'retour' => $i->depart?->date_retour?->toDateString(),
                'detail' => $i->depart?->voyage?->nom ?? 'Voyage', 'trajet' => null,
                'reste' => (float) ($i->reste_calc ?? 0),
                ...self::client($i->client),
                'personnes' => self::personnesInscription($i),
            ]);

        $visas = DemandeVisa::query()
            ->select('demandes_visa.*')
            ->when($avecReste, fn ($q) => $q->selectRaw(FactureFilters::sqlResteDe('demande_visa_id', 'demandes_visa.id') . ' as reste_calc'))
            ->with(['client' => $client, 'demandeurs:id,demande_visa_id,nom,prenom,passeport_expiration'])
            ->where('statut', '!=', DemandeVisa::STATUT_ANNULE)
            ->whereBetween('date_voyage', [$de, $a])
            ->limit(self::LIMITE)->get()
            ->map(function (DemandeVisa $v) {
                $demandeurs = $v->demandeurs
                    ->map(fn ($p) => ['nom' => trim("{$p->prenom} {$p->nom}"), 'expiration' => $p->passeport_expiration?->toDateString()])
                    ->filter(fn ($p) => $p['nom'] !== '')->values()->all();

                return [
                    'suivi_par' => SuiviPar::id($v),
                    'source' => 'visa', 'id' => $v->id, 'cle' => "visa:{$v->id}", 'url' => "/visas/{$v->id}",
                    'reference' => $v->reference, 'statut' => $v->statut, 'type' => 'visa',
                    'date' => $v->date_voyage?->toDateString(), 'retour' => $v->date_retour?->toDateString(),
                    'detail' => trim('Visa ' . ($v->pays_destination ?? '')), 'trajet' => null,
                    'reste' => (float) ($v->reste_calc ?? 0),
                    ...self::client($v->client),
                    'personnes' => $demandeurs ?: self::personnesClient($v->client),
                ];
            });

        return collect()->merge($reservations)->merge($inscriptions)->merge($visas)
            ->filter(fn ($v) => $v['date'] && $v['date'] >= $de && $v['date'] <= $a)
            ->sortBy([['date', 'asc'], ['cle', 'asc']])
            ->values();
    }

    private static function depuisReservation(Reservation $r): array
    {
        $fd = $r->flightDetails;
        $hd = $r->hotelDetails;
        $cd = $r->carDetails;
        $apres = fn ($retour, $depart) => $retour && $depart && Carbon::parse($retour)->gt(Carbon::parse($depart)) ? $retour : null;

        // Même ordre que le tableau de bord : vol, hôtel, voiture, puis champs de la réservation
        [$date, $retour, $detail, $trajet] = match (true) {
            (bool) $fd?->date_depart  => [$fd->date_depart, $apres($fd->date_arrivee, $fd->date_depart), $fd->compagnie, ['de' => $fd->ville_depart, 'vers' => $fd->ville_arrivee]],
            (bool) $hd?->date_arrivee => [$hd->date_arrivee, $hd->date_depart, $hd->etablissement, null],
            (bool) $cd?->date_prise   => [$cd->date_prise, $cd->date_restitution, $cd->vehicule, null],
            default                   => [$r->date_depart, $apres($r->date_arrivee, $r->date_depart), $r->compagnie, ['de' => $r->ville_depart, 'vers' => $r->ville_arrivee]],
        };
        if ($trajet && ! $trajet['de'] && ! $trajet['vers']) {
            $trajet = null;
        }

        return [
            'suivi_par' => SuiviPar::id($r),
            'source' => 'reservation', 'id' => $r->id, 'cle' => "reservation:{$r->id}", 'url' => "/reservations/{$r->id}",
            'reference' => $r->reference, 'statut' => $r->statut, 'type' => $r->type,
            'date' => $date ? Carbon::parse($date)->toDateString() : null,
            'retour' => $retour ? Carbon::parse($retour)->toDateString() : null,
            'detail' => $detail ?: $r->type_label, 'trajet' => $trajet,
            'reste' => (float) ($r->reste_calc ?? 0),
            ...self::client($r->client),
            'personnes' => self::personnesClient($r->client),
        ];
    }

    private static function client(?Client $c): array
    {
        return [
            'client_id' => $c?->id,
            'client'    => $c ? trim("{$c->prenom} {$c->nom}") : null,
            'prenom'    => $c?->prenom,
            'telephone' => $c?->telephone,
        ];
    }

    /** Les voyageurs saisis ; le client aussi, tant que la liste n'est pas complète sans lui. */
    private static function personnesInscription(Inscription $i): array
    {
        $voyageurs = VoyageursDepart::de($i);
        $dedans = $i->voyageurs->contains(fn ($v) => ClientIdentite::estLui($i->client, $v->prenom, $v->nom));
        $liste = $voyageurs->map(fn ($v) => [
            'nom' => trim("{$v['prenom']} {$v['nom']}"),
            'expiration' => $v['passeport_expiration'] ? substr((string) $v['passeport_expiration'], 0, 10) : null,
        ])->all();

        return $dedans || $voyageurs->count() >= max(1, VoyageursDepart::attendus($i)) ? $liste : [...$liste, ...self::personnesClient($i->client)];
    }

    private static function personnesClient(?Client $c): array
    {
        return $c ? [['nom' => trim("{$c->prenom} {$c->nom}"), 'expiration' => $c->passeport_expiration?->toDateString()]] : [];
    }

    /** Ce que la page reçoit : jamais de passeport ni de note. */
    private static function item(array $v, array $plus): array
    {
        return [
            'source' => $v['source'], 'id' => $v['id'], 'url' => $v['url'], 'reference' => $v['reference'],
            'type' => $v['type'], 'date' => $v['date'], 'retour' => $v['retour'],
            'detail' => $v['detail'], 'trajet' => $v['trajet'],
            'client_id' => $v['client_id'], 'client' => $v['client'], 'prenom' => $v['prenom'], 'telephone' => $v['telephone'],
            ...$plus,
        ];
    }

    public const LIBELLES = [
        'reste'      => ['départ avec un reste à payer', 'départs avec un reste à payer'],
        'echeances'  => ['échéance à relancer', 'échéances à relancer'],
        'prestations' => ['départ avec des prestations à réserver', 'départs avec des prestations à réserver'],
        'passeports' => ['passeport à vérifier', 'passeports à vérifier'],
        'devis'      => ['devis pas encore confirmé', 'devis pas encore confirmés'],
        'visas'      => ['visa pas encore obtenu', 'visas pas encore obtenus'],
        'cotations'  => ['devis à relancer', 'devis à relancer'],
    ];

    /** « 2 départs avec un reste à payer, 1 passeport à vérifier » */
    public static function resume(array $urgents): string
    {
        $parts = [];
        foreach (self::LIBELLES as $cle => [$un, $plusieurs]) {
            $n = count($urgents[$cle] ?? []);
            if ($n > 0) {
                $parts[] = $n . ' ' . ($n > 1 ? $plusieurs : $un);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Titre et texte de la notification : ce qu'il y a à régler, et pour qui.
     *
     * @return array{0: string, 1: string}
     */
    public static function annonce(array $urgents): array
    {
        $urgents = array_filter($urgents);
        $items = array_merge(...array_values($urgents));
        $n = count($items);
        $qui = collect($items)->map(fn (array $i) => ($i['client'] ?? null) ?: ($i['detail'] ?? null))->filter()->unique()->values();
        $noms = $qui->take(3)->join(', ', ' et ') . ($qui->count() > 3 ? ' et ' . ($qui->count() - 3) . ' de plus' : '');
        $seul = $n === 1 && ($items[0]['client'] ?? null) && ($items[0]['detail'] ?? null) ? "{$noms}, {$items[0]['detail']}" : $noms;
        $resume = self::resume($urgents);

        return count($urgents) === 1
            ? [$resume, NotificationService::phrases($seul, 'Ouvrez la page Rappels pour vous en occuper')]
            : ["{$n} rappels à traiter", NotificationService::phrases($resume, $noms ? "Pour {$noms}" : null)];
    }

    /** Clés triées des éléments : la notification ne repart que s'il en apparaît de nouvelles. */
    public static function cles(array $items): array
    {
        $cles = array_values(array_unique(array_column($items, 'cle')));
        sort($cles);

        return $cles;
    }
}
