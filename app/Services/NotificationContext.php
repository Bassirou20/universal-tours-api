<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Cotation;
use App\Models\CotationReponse;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Notification;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\ReservationPenalite;
use App\Models\User;
use App\Models\VoyageDepart;
use Carbon\Carbon;

/**
 * Contexte d'une notification, recalculé À L'OUVERTURE (état actuel, pas celui du
 * moment de l'envoi), à partir des identifiants stockés dans `data`.
 *
 * Forme renvoyée (générique, affichée telle quelle par le panneau de détail) :
 *  - etat       : { tone: green|red|amber|navy, message } | null  — situation actuelle
 *  - introuvable: bool                                             — élément supprimé depuis
 *  - client     : { id, nom, telephone, email } | null
 *  - sections   : [{ titre, lignes: [{ label, valeur, tone? }] }]
 *  - liste      : { titre, items: [{ titre, sous_titre, valeur, url, tone? }] } | null
 *  - facture    : { id, numero, total, paye, reste } | null        — pour Encaisser / Relancer
 *  - liens      : [{ label, url }]                                  — le premier est l'action principale
 *
 * Les modèles portent le scope multi-agences : un identifiant d'une autre agence
 * est introuvable (et la notification elle-même est filtrée par utilisateur).
 */
class NotificationContext
{
    private const MODES = [
        'especes' => 'Espèces', 'wave' => 'Wave', 'orange_money' => 'Orange Money', 'free_money' => 'Mixx by Yas',
        'virement' => 'Virement', 'carte' => 'Carte bancaire', 'cheque' => 'Chèque', 'avoir' => 'Avoir client',
    ];

    public static function build(Notification $n): array
    {
        $d = (array) ($n->data ?? []);
        $ctx = match (true) {
            in_array($n->type, ['payment_received', 'invoice_paid'], true) => self::facture($d),
            $n->type === 'invoice_overdue' && ! empty($d['groupe'])         => self::relances($d),
            $n->type === 'invoice_overdue'                                  => self::facture($d),
            in_array($n->type, ['reservation_created', 'reservation_confirmed', 'reservation_cancelled', 'penalty_applied'], true) => self::reservation($d),
            in_array($n->type, ['visa_created', 'visa_granted', 'visa_refused', 'client_piece'], true) => self::visa($d),
            $n->type === 'client_justificatif' => ! empty($d['reservation_id']) ? self::reservation($d) : self::visa($d),
            in_array($n->type, ['inscription_created', 'inscription_cancelled', 'inscription_sans_acompte'], true) => self::inscription($d),
            in_array($n->type, ['place_liberee', 'depart_annule'], true)     => self::depart($d),
            in_array($n->type, ['proposition_acceptee', 'proposition_question'], true) => self::proposition($d),
            $n->type === 'daily_summary'                                    => self::recap($d, $n),
            $n->type === 'rappels'                                          => self::rappels(),
            $n->type === 'clients_a_relancer'                               => self::clientsARelancer(),
            str_starts_with($n->type, 'subscription_')                      => self::abonnement($n),
            in_array($n->type, ['user_created', 'password_reset'], true)    => self::utilisateur($d, $n),
            default                                                         => [],
        };

        if (! empty($ctx['etat']['message'])) {
            $ctx['etat']['message'] = mb_strtoupper(mb_substr($ctx['etat']['message'], 0, 1)) . mb_substr($ctx['etat']['message'], 1);
        }

        return array_merge([
            'etat' => null, 'introuvable' => false, 'client' => null, 'sections' => [],
            'liste' => null, 'facture' => null, 'liens' => $n->url ? [['label' => 'Ouvrir', 'url' => $n->url]] : [],
            'auteur' => $d['acteur'] ?? null,
        ], $ctx);
    }

    // ── Paiements et factures ───────────────────────────────────────────────

    private static function facture(array $d): array
    {
        $f = isset($d['facture_id']) ? Facture::with(['paiements', 'reservation.client', 'demandeVisa.client', 'inscription.client', 'inscription.depart.voyage'])->find($d['facture_id']) : null;
        if (! $f) {
            return self::introuvable('Cette facture a été supprimée.');
        }
        $paye = (float) $f->paiements->where('statut', 'recu')->sum('montant');
        $total = (float) $f->montant_total;
        $reste = max(0, $total - $paye);
        [$objet, $url, $client] = self::objetFacture($f);

        $sections = [];
        if (! empty($d['paiement_id']) && ($p = $f->paiements->firstWhere('id', (int) $d['paiement_id']))) {
            $sections[] = ['titre' => 'Paiement', 'lignes' => array_values(array_filter([
                self::ligne('Montant', self::money($p->montant)),
                self::ligne('Mode', self::MODES[$p->mode_paiement] ?? $p->mode_paiement),
                $p->reference ? self::ligne('Référence', $p->reference) : null,
                self::ligne('Date', self::date($p->date_paiement)),
                $p->statut !== 'recu' ? self::ligne('Statut', $p->statut === 'annule' ? 'Annulé depuis' : $p->statut, 'red') : null,
            ]))];
        } elseif (! empty($d['paiement_id'])) {
            $sections[] = ['titre' => 'Paiement', 'lignes' => [self::ligne('Statut', 'Paiement supprimé depuis', 'red')]];
        }
        $sections[] = ['titre' => "Facture {$f->numero}", 'lignes' => array_values(array_filter([
            $objet ? self::ligne('Pour', $objet) : null,
            self::ligne('Total', self::money($total)),
            self::ligne('Encaissé', self::money($paye), 'green'),
            self::ligne('Reste à payer', self::money($reste), $reste > 0 ? 'red' : null),
            self::ligne('Émise le', self::date($f->date_facture ?? $f->created_at)),
        ]))];

        $paiements = $f->paiements->sortByDesc('id')->take(8)->map(fn ($p) => [
            'titre' => self::money($p->montant) . ', ' . (self::MODES[$p->mode_paiement] ?? $p->mode_paiement),
            'sous_titre' => self::date($p->date_paiement) . ($p->reference ? ", {$p->reference}" : ''),
            'valeur' => $p->statut === 'recu' ? 'Reçu' : ucfirst((string) $p->statut),
            'url' => null, 'tone' => $p->statut === 'recu' ? 'green' : 'amber',
        ])->values()->all();

        return [
            'etat' => $f->statut === 'annule'
                ? ['tone' => 'red', 'message' => 'Cette facture a été annulée.']
                : ($reste <= 0
                    ? ['tone' => 'green', 'message' => 'Facture soldée.']
                    : ['tone' => 'amber', 'message' => 'Il reste ' . self::money($reste) . ' à encaisser.']),
            'client' => $client,
            'sections' => $sections,
            'liste' => $paiements ? ['titre' => 'Paiements de la facture', 'items' => $paiements] : null,
            'facture' => $f->statut === 'annule' ? null : ['id' => $f->id, 'numero' => $f->numero, 'total' => $total, 'paye' => $paye, 'reste' => $reste],
            'liens' => array_values(array_filter([
                $url ? ['label' => match (true) {
                    str_starts_with($url, '/visas') => 'Ouvrir la demande de visa',
                    str_starts_with($url, '/inscriptions') => "Ouvrir l'inscription",
                    default => 'Ouvrir la réservation',
                }, 'url' => $url] : null,
                ['label' => 'Voir la facture', 'url' => "/factures?voir={$f->id}"],
            ])),
        ];
    }

    private static function relances(array $d): array
    {
        $jours = max(1, (int) ($d['jours'] ?? 7));
        $sqlPaye = \App\Support\FactureFilters::SQL_PAYE;
        $base = \App\Support\FactureFilters::dues(Facture::query())
            ->whereRaw('date(coalesce(date_facture, created_at)) <= ?', [now()->subDays($jours)->toDateString()]);

        $n = (clone $base)->count();
        $reste = (float) (clone $base)->selectRaw("coalesce(sum(montant_total - {$sqlPaye}), 0) as r")->value('r');
        $items = (clone $base)->select('factures.*')->selectRaw("{$sqlPaye} as paye_calc")
            ->with(['reservation.client', 'demandeVisa.client', 'inscription.client', 'inscription.depart.voyage', 'dossier.client'])
            ->orderByRaw('coalesce(date_facture, created_at)')->limit(12)->get()
            ->map(function (Facture $f) {
                [$objet, , $client] = self::objetFacture($f);
                $age = (int) Carbon::parse($f->date_facture ?? $f->created_at)->startOfDay()->diffInDays(now()->startOfDay());
                return [
                    'titre' => $client['nom'] ?? ($objet ?? $f->numero),
                    'sous_titre' => "{$f->numero}, il y a {$age} j" . ($client['telephone'] ?? null ? ", {$client['telephone']}" : ''),
                    'valeur' => self::money(max(0, (float) $f->montant_total - (float) $f->paye_calc)),
                    'url' => "/factures?voir={$f->id}",
                    'tone' => $age > 30 ? 'red' : 'amber',
                ];
            })->all();

        return [
            'etat' => $n === 0
                ? ['tone' => 'green', 'message' => 'Plus aucune facture à relancer : tout a été encaissé depuis.']
                : ['tone' => 'amber', 'message' => "Aujourd'hui : {$n} facture" . ($n > 1 ? 's' : '') . ' à relancer, ' . self::money($reste) . ' restant dû.'],
            'sections' => [['titre' => 'Au moment de la notification', 'lignes' => [
                self::ligne('Factures', (string) ($d['nombre'] ?? '—')),
                self::ligne('Reste dû', isset($d['reste']) ? self::money($d['reste']) : '—'),
                self::ligne('Critère', "non soldées depuis plus de {$jours} jours"),
            ]]],
            'liste' => $items ? ['titre' => 'Les plus anciennes' . ($n > count($items) ? ' (' . count($items) . " sur {$n})" : ''), 'items' => $items] : null,
            'liens' => [['label' => 'Voir toutes les factures à suivre', 'url' => '/factures?follow=1']],
        ];
    }

    // ── Réservations ────────────────────────────────────────────────────────

    private static function reservation(array $d): array
    {
        $r = isset($d['reservation_id'])
            ? Reservation::with(['client', 'factures.paiements', 'flightDetails', 'hotelDetails', 'carDetails'])->find($d['reservation_id'])
            : null;
        if (! $r) {
            return self::introuvable('Cette réservation a été supprimée.');
        }
        $f = $r->factures->where('statut', '!=', 'annule')->sortByDesc('id')->first();
        $paye = $f ? (float) $f->paiements->where('statut', 'recu')->sum('montant') : 0.0;
        $reste = $f ? max(0, (float) $f->montant_total - $paye) : 0.0;

        $lignes = [
            self::ligne('Référence', $r->reference),
            self::ligne('Type', $r->type_label),
            self::ligne('Statut', self::statutReservation($r->statut), $r->statut === Reservation::STATUT_ANNULE ? 'red' : null),
        ];
        if ($fd = $r->flightDetails) {
            $lignes[] = self::ligne('Trajet', trim(($fd->ville_depart ?? '—') . ' - ' . ($fd->ville_arrivee ?? '—')));
            $lignes[] = self::ligne('Départ', self::date($fd->date_depart));
            if ($fd->compagnie) $lignes[] = self::ligne('Compagnie', $fd->compagnie);
        } elseif ($h = $r->hotelDetails) {
            $lignes[] = self::ligne('Hôtel', trim($h->etablissement . ($h->ville ? ", {$h->ville}" : '')));
            $lignes[] = self::ligne('Séjour', self::date($h->date_arrivee) . ' au ' . self::date($h->date_depart));
        } elseif ($c = $r->carDetails) {
            $lignes[] = self::ligne('Véhicule', $c->vehicule);
            $lignes[] = self::ligne('Location', self::date($c->date_prise) . ' au ' . self::date($c->date_restitution));
        }
        $lignes[] = self::ligne('Montant', self::money($r->montant_total));
        if ($f) {
            $lignes[] = self::ligne('Encaissé', self::money($paye), 'green');
            $lignes[] = self::ligne('Reste à payer', self::money($reste), $reste > 0 ? 'red' : null);
        }
        $sections = [['titre' => 'Réservation', 'lignes' => array_values(array_filter($lignes))]];

        if (! empty($d['penalite_id']) && ($pen = ReservationPenalite::find($d['penalite_id']))) {
            $sections[] = ['titre' => 'Pénalité', 'lignes' => array_values(array_filter([
                self::ligne('Montant', self::money($pen->montant)),
                $pen->motif ? self::ligne('Motif', $pen->motif) : null,
                self::ligne('Appliquée le', self::date($pen->imposed_at ?? $pen->created_at)),
            ]))];
        }

        return [
            'etat' => $r->statut === Reservation::STATUT_ANNULE
                ? ['tone' => 'red', 'message' => 'Réservation annulée.']
                : ($f && $reste > 0 ? ['tone' => 'amber', 'message' => 'Il reste ' . self::money($reste) . ' à encaisser.']
                    : ($f ? ['tone' => 'green', 'message' => 'Réservation entièrement payée.'] : null)),
            'client' => self::client($r->client),
            'sections' => $sections,
            'facture' => $f && $r->statut !== Reservation::STATUT_ANNULE
                ? ['id' => $f->id, 'numero' => $f->numero, 'total' => (float) $f->montant_total, 'paye' => $paye, 'reste' => $reste] : null,
            'liens' => [['label' => 'Ouvrir la réservation', 'url' => "/reservations/{$r->id}"]],
        ];
    }

    // ── Visas ───────────────────────────────────────────────────────────────

    private static function visa(array $d): array
    {
        $v = isset($d['demande_visa_id']) ? DemandeVisa::with(['client', 'demandeurs', 'documents', 'factures.paiements'])->find($d['demande_visa_id']) : null;
        if (! $v) {
            return self::introuvable('Cette demande de visa a été supprimée.');
        }
        $f = $v->factures->where('statut', '!=', 'annule')->sortByDesc('id')->first();
        $paye = $f ? (float) $f->paiements->where('statut', 'recu')->sum('montant') : 0.0;
        $reste = max(0, (float) $v->montant_total - $paye);
        $etapes = ['constitution' => 'Constitution', 'depose' => 'Déposé', 'en_traitement' => 'En traitement',
            'decide' => 'Décision rendue', 'restitue' => 'Restitué', 'annule' => 'Annulé'];
        $focus = isset($d['demandeur_id']) ? $v->demandeurs->firstWhere('id', (int) $d['demandeur_id']) : null;

        $sections = [];
        if ($focus) {
            $sections[] = ['titre' => trim("{$focus->prenom} {$focus->nom}"), 'lignes' => array_values(array_filter([
                self::ligne('Décision', ['accorde' => 'Accordé', 'refuse' => 'Refusé', 'en_attente' => 'En attente'][$focus->decision] ?? $focus->decision,
                    $focus->decision === 'accorde' ? 'green' : ($focus->decision === 'refuse' ? 'red' : null)),
                $focus->visa_numero ? self::ligne('N° de visa', $focus->visa_numero) : null,
                $focus->visa_debut ? self::ligne('Validité', self::date($focus->visa_debut) . ($focus->visa_fin ? ' au ' . self::date($focus->visa_fin) : '')) : null,
                $focus->motif_refus ? self::ligne('Motif du refus', $focus->motif_refus, 'red') : null,
                $focus->passeport_numero ? self::ligne('Passeport', $focus->passeport_numero) : null,
            ]))];
        }
        $sections[] = ['titre' => "Demande {$v->reference}", 'lignes' => array_values(array_filter([
            self::ligne('Destination', $v->pays_destination . ($v->type_visa ? ', ' . ucfirst(str_replace('_', ' ', $v->type_visa)) : '')),
            self::ligne('Étape', $etapes[$v->statut] ?? $v->statut, $v->statut === 'annule' ? 'red' : null),
            $v->date_voyage ? self::ligne('Départ prévu', self::date($v->date_voyage)) : null,
            self::ligne('Pièces reçues', (string) $v->documents->whereIn('statut', ['recu', 'valide'])->count()),
            self::ligne('Montant', self::money($v->montant_total)),
            self::ligne('Reste à payer', self::money($reste), $reste > 0 ? 'red' : null),
        ]))];

        $items = $v->demandeurs->map(fn ($p) => [
            'titre' => trim("{$p->prenom} {$p->nom}"),
            'sous_titre' => $p->passeport_numero ? "Passeport {$p->passeport_numero}" : 'Passeport non renseigné',
            'valeur' => ['accorde' => 'Accordé', 'refuse' => 'Refusé', 'en_attente' => 'En attente'][$p->decision] ?? $p->decision,
            'url' => null, 'tone' => $p->decision === 'accorde' ? 'green' : ($p->decision === 'refuse' ? 'red' : null),
        ])->values()->all();

        return [
            'etat' => $v->statut === 'annule' ? ['tone' => 'red', 'message' => 'Demande annulée.']
                : ['tone' => 'navy', 'message' => 'dossier à l’étape « ' . ($etapes[$v->statut] ?? $v->statut) . ' ».'],
            'client' => self::client($v->client),
            'sections' => $sections,
            'liste' => ['titre' => 'Demandeurs', 'items' => $items],
            'facture' => $f && $v->statut !== 'annule' ? ['id' => $f->id, 'numero' => $f->numero, 'total' => (float) $f->montant_total, 'paye' => $paye, 'reste' => $reste] : null,
            'liens' => [['label' => 'Ouvrir la demande', 'url' => "/visas/{$v->id}"]],
        ];
    }

    // ── Voyages ─────────────────────────────────────────────────────────────

    private static function inscription(array $d): array
    {
        $i = isset($d['inscription_id']) ? Inscription::with(['client', 'depart.voyage', 'lignes', 'voyageurs', 'factures.paiements'])->find($d['inscription_id']) : null;
        if (! $i) {
            return self::introuvable("Cette inscription n'existe plus.");
        }
        $f = $i->factures->first();
        $paye = $f ? (float) $f->paiements->where('statut', 'recu')->sum('montant') : 0.0;
        $reste = max(0, $i->montant_du - $paye);

        return [
            'etat' => match ($i->statut) {
                Inscription::ANNULEE => ['tone' => 'red', 'message' => 'inscription annulée' . ($i->motif_annulation ? " ({$i->motif_annulation})" : '') . '.'],
                Inscription::ATTENTE => ['tone' => 'amber', 'message' => "en liste d'attente."],
                default => $reste > 0 ? ['tone' => 'amber', 'message' => 'Il reste ' . self::money($reste) . ' à encaisser.'] : ['tone' => 'green', 'message' => 'inscription payée.'],
            },
            'client' => self::client($i->client),
            'sections' => [['titre' => "Inscription {$i->reference}", 'lignes' => array_values(array_filter([
                self::ligne('Voyage', $i->depart?->voyage?->nom),
                self::ligne('Départ', self::date($i->depart?->date_depart)),
                self::ligne('Personnes', $i->lignes->map(fn ($l) => "{$l->libelle} ({$l->quantite})")->implode(', ')),
                self::ligne('Montant', self::money($i->montant_total)),
                self::ligne('Reste à payer', self::money($reste), $reste > 0 ? 'red' : null),
            ]))]],
            'liste' => $i->voyageurs->isEmpty() ? null : ['titre' => 'Voyageurs', 'items' => $i->voyageurs->map(fn ($v) => ['titre' => trim("{$v->prenom} {$v->nom}"), 'url' => null, 'tone' => null])->values()->all()],
            'facture' => $f && $f->statut !== 'annule' ? ['id' => $f->id, 'numero' => $f->numero, 'total' => (float) $f->montant_total, 'paye' => $paye, 'reste' => $reste] : null,
            'liens' => [['label' => "Ouvrir l'inscription", 'url' => "/inscriptions/{$i->id}"]],
        ];
    }

    /** Proposition en ligne : l'accord du client, ses questions, et où en est la cotation. */
    private static function proposition(array $d): array
    {
        $c = isset($d['cotation_id']) ? Cotation::with(['client', 'reponses', 'inscription'])->find($d['cotation_id']) : null;
        if (! $c) {
            return self::introuvable("Cette cotation n'existe plus.");
        }
        $accord = $c->reponses->firstWhere('type', CotationReponse::ACCORD);
        $questions = $c->reponses->where('type', CotationReponse::QUESTION)->take(5);

        return [
            'etat' => match (true) {
                (bool) $c->inscription_id => ['tone' => 'green', 'message' => 'Inscription créée.'],
                $c->statut === 'acceptee' => ['tone' => 'amber', 'message' => "Le client a accepté : il reste à créer son inscription."],
                default => ['tone' => 'navy', 'message' => 'Le client a la proposition, pas encore acceptée.'],
            },
            'client' => self::client($c->client),
            'sections' => [['titre' => "Proposition {$c->reference}", 'lignes' => array_values(array_filter([
                self::ligne('Voyage', $c->titre),
                self::ligne('Départ', self::date($c->date_debut)),
                $accord ? self::ligne('Acceptée par', $accord->nom . ', le ' . $accord->created_at->format('d/m/Y à H:i')) : null,
                $accord?->formule_nom ? self::ligne('Formule', $accord->formule_nom) : null,
                self::ligne($accord ? 'Prix accepté' : 'Prix proposé', self::money($accord?->montant ?? $c->prix_total)),
            ]))]],
            'liste' => $questions->isEmpty() ? null : ['titre' => 'Questions du client', 'items' => $questions->map(fn ($q) => [
                'titre' => $q->message, 'sous_titre' => $q->nom . ', le ' . $q->created_at->format('d/m/Y à H:i'), 'url' => null, 'tone' => null,
            ])->values()->all()],
            'liens' => $c->inscription_id
                ? [['label' => "Ouvrir l'inscription", 'url' => "/inscriptions/{$c->inscription_id}"]]
                : [['label' => 'Ouvrir la cotation', 'url' => "/cotations/{$c->id}"]],
        ];
    }

    private static function depart(array $d): array
    {
        $dep = isset($d['depart_id']) ? VoyageDepart::with('voyage')->find($d['depart_id']) : null;
        if (! $dep) {
            return self::introuvable("Ce départ n'existe plus.");
        }
        $actives = $dep->inscriptions()->with('client')->where('statut', '!=', Inscription::ANNULEE)->orderBy('id')->get();
        $prises = (int) $actives->where('statut', Inscription::INSCRIT)->sum('nb_places');

        return [
            'etat' => $dep->statut === VoyageDepart::ANNULE
                ? ['tone' => $actives->isEmpty() ? 'navy' : 'red', 'message' => 'départ annulé' . ($actives->isEmpty() ? ', tout est traité.' : ', ' . $actives->count() . ' inscription(s) à reporter ou à annuler.')]
                : ['tone' => 'navy', 'message' => $dep->places === null ? "{$prises} place(s) prise(s)." : max(0, $dep->places - $prises) . " place(s) libre(s) sur {$dep->places}."],
            'sections' => [['titre' => (string) $dep->voyage?->nom, 'lignes' => array_values(array_filter([
                self::ligne('Départ', self::date($dep->date_depart)),
                self::ligne('Places prises', $prises . ($dep->places ? " sur {$dep->places}" : '')),
                self::ligne('Motif', $dep->motif_annulation),
            ]))]],
            'liste' => $actives->isEmpty() ? null : ['titre' => 'Inscriptions', 'items' => $actives->take(12)->map(fn ($i) => [
                'titre' => $i->client ? trim("{$i->client->prenom} {$i->client->nom}") : $i->reference,
                'sous_titre' => $i->reference, 'valeur' => $i->statut === Inscription::ATTENTE ? "Liste d'attente" : 'Inscrit',
                'url' => "/inscriptions/{$i->id}", 'tone' => $i->statut === Inscription::ATTENTE ? 'amber' : null,
            ])->values()->all()],
            'liens' => [['label' => 'Ouvrir le départ', 'url' => "/departs/{$dep->id}"]],
        ];
    }

    // ── Récap du jour ───────────────────────────────────────────────────────

    private static function recap(array $d, Notification $n): array
    {
        $jour = $d['date'] ?? $n->created_at->toDateString();
        $res = Reservation::with('client')->whereDate('created_at', $jour)->latest('id')->limit(10)->get();
        $visas = DemandeVisa::with('client')->whereDate('created_at', $jour)->latest('id')->limit(5)->get();
        $paiements = Paiement::where('statut', 'recu')->whereDate('date_paiement', $jour);
        $total = (float) (clone $paiements)->sum('montant');

        $items = $res->map(fn ($r) => [
            'titre' => $r->reference, 'sous_titre' => trim(($r->client ? "{$r->client->prenom} {$r->client->nom}, " : '') . $r->type_label),
            'valeur' => self::money($r->montant_total), 'url' => "/reservations/{$r->id}", 'tone' => null,
        ])->concat($visas->map(fn ($v) => [
            'titre' => $v->reference, 'sous_titre' => trim(($v->client ? "{$v->client->prenom} {$v->client->nom}, " : '') . "Visa {$v->pays_destination}"),
            'valeur' => self::money($v->montant_total), 'url' => "/visas/{$v->id}", 'tone' => null,
        ]))->values()->all();

        return [
            'sections' => [['titre' => 'Journée du ' . self::date($jour), 'lignes' => [
                self::ligne('Réservations', (string) Reservation::whereDate('created_at', $jour)->count()),
                self::ligne('Demandes de visa', (string) DemandeVisa::whereDate('created_at', $jour)->count()),
                self::ligne('Inscriptions aux voyages', (string) Inscription::whereDate('created_at', $jour)->count()),
                self::ligne('Paiements reçus', (string) (clone $paiements)->where('montant', '>', 0)->count()),
                self::ligne('Encaissé', self::money($total), 'green'),
            ]]],
            'liste' => $items ? ['titre' => 'Créées ce jour-là', 'items' => $items] : null,
            'liens' => [['label' => 'Ouvrir le tableau de bord', 'url' => '/dashboard']],
        ];
    }

    // ── Compte ──────────────────────────────────────────────────────────────

    private static function abonnement(Notification $n): array
    {
        $a = $n->agency_id ? Agency::find($n->agency_id) : null;
        if (! $a) {
            return [];
        }
        return [
            'etat' => match (true) {
                $a->status === Agency::STATUS_ACTIVE => ['tone' => 'green', 'message' => 'Abonnement actif.'],
                $a->status === Agency::STATUS_TRIAL && $a->trial_ends_at?->isFuture() => ['tone' => 'amber', 'message' => "Essai gratuit jusqu'au " . self::date($a->trial_ends_at) . '.'],
                $a->status === Agency::STATUS_TRIAL => ['tone' => 'red', 'message' => 'Essai gratuit terminé.'],
                default => ['tone' => 'red', 'message' => 'Abonnement ' . $a->status . '.'],
            },
            'sections' => [['titre' => 'Abonnement', 'lignes' => array_values(array_filter([
                self::ligne('Formule', ucfirst((string) $a->plan)),
                $a->next_billing_at ? self::ligne('Prochaine échéance', self::date($a->next_billing_at)) : null,
            ]))]],
            'liens' => [['label' => "Gérer l'abonnement", 'url' => '/agency/abonnement']],
        ];
    }

    private static function utilisateur(array $d, Notification $n): array
    {
        $u = isset($d['user_id']) ? User::find($d['user_id']) : ($n->type === 'password_reset' ? User::find($n->user_id) : null);
        if (! $u) {
            return $n->type === 'user_created' ? self::introuvable('Cet utilisateur a été supprimé.') : [];
        }
        return [
            'sections' => [['titre' => 'Utilisateur', 'lignes' => array_values(array_filter([
                self::ligne('Nom', trim("{$u->prenom} {$u->nom}")),
                self::ligne('Email', $u->email),
                self::ligne('Rôle', ucfirst((string) $u->role)),
                self::ligne('Compte', $u->actif ? 'Actif' : 'Désactivé', $u->actif ? 'green' : 'red'),
            ]))]],
            'liens' => [$n->type === 'password_reset' ? ['label' => 'Changer mon mot de passe', 'url' => '/profile'] : ['label' => 'Voir les utilisateurs', 'url' => '/users']],
        ];
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    /** Libellé de l'objet facturé, lien et client (réservation, demande de visa ou inscription). */
    private static function objetFacture(Facture $f): array
    {
        $r = $f->reservation;
        $v = $f->demandeVisa;
        $i = $f->inscription;
        $d = $f->estGroupe() ? $f->dossier : null;
        $objet = $r ? "Réservation {$r->reference}" : ($v ? "Demande de visa {$v->reference}" : ($i ? "Inscription {$i->reference}, {$i->intitule()}" : ($d ? "Dossier {$d->reference}" : null)));
        $url = $r ? "/reservations/{$r->id}" : ($v ? "/visas/{$v->id}" : ($i ? "/inscriptions/{$i->id}" : ($d ? "/dossiers/{$d->id}" : null)));

        return [$objet, $url, self::client($r?->client ?? $v?->client ?? $i?->client ?? $d?->client)];
    }

    private static function client($c): ?array
    {
        return $c ? ['id' => $c->id, 'nom' => trim(($c->prenom ?? '') . ' ' . ($c->nom ?? '')) ?: null, 'telephone' => $c->telephone, 'email' => $c->email] : null;
    }

    private static function introuvable(string $message): array
    {
        return ['introuvable' => true, 'etat' => ['tone' => 'red', 'message' => $message], 'liens' => []];
    }

    // ── Rappels avant les départs ───────────────────────────────────────────

    private static function rappels(): array
    {
        $u = Rappels::urgents();
        $court = fn ($v) => $v ? Carbon::parse($v)->format('d/m') : '';
        $objet = fn (array $x) => $x['trajet'] ? implode(' vers ', array_filter([$x['trajet']['de'] ?? null, $x['trajet']['vers'] ?? null])) : $x['detail'];
        $items = [
            ...array_map(fn ($x) => ['titre' => $x['client'] ?? $x['reference'], 'sous_titre' => "Départ le {$court($x['date'])}" . ($objet($x) ? ', ' . $objet($x) : ''),
                'valeur' => self::money($x['montant']), 'url' => $x['url'], 'tone' => 'amber'], $u['reste']),
            ...array_map(fn ($x) => ['titre' => $x['client'] ?? $x['reference'],
                'sous_titre' => ($x['en_retard'] ? "Échéance du {$court($x['date'])} passée" : "Échéance le {$court($x['date'])}") . ", facture {$x['reference']}",
                'valeur' => self::money($x['montant']), 'url' => $x['url'], 'tone' => $x['en_retard'] ? 'red' : 'amber'], $u['echeances'] ?? []),
            ...array_map(fn ($x) => ['titre' => $x['detail'],
                'sous_titre' => "Départ le {$court($x['date'])}, " . ($x['option'] ? ($x['option_passee'] ? 'option terminée le ' : "option jusqu'au ") . $court($x['option']) : 'prestations à réserver'),
                'valeur' => "{$x['nombre']} sur {$x['total']}", 'url' => $x['url'], 'tone' => $x['option'] ? 'red' : 'amber'], $u['prestations'] ?? []),
            ...array_map(fn ($x) => ['titre' => $x['personne'], 'sous_titre' => ($x['expire_avant_depart'] ? 'Passeport expiré' : 'Passeport valable') . " jusqu'au {$court($x['expiration'])}, départ le {$court($x['date'])}",
                'valeur' => null, 'url' => $x['url'], 'tone' => 'red'], $u['passeports']),
            ...array_map(fn ($x) => ['titre' => $x['client'] ?? $x['reference'], 'sous_titre' => "Devis pas confirmé, départ le {$court($x['date'])}",
                'valeur' => null, 'url' => $x['url'], 'tone' => 'amber'], $u['devis']),
            ...array_map(fn ($x) => ['titre' => $x['client'] ?? $x['reference'], 'sous_titre' => "{$x['etape']}, départ le {$court($x['date'])}",
                'valeur' => null, 'url' => $x['url'], 'tone' => 'amber'], $u['visas']),
        ];
        $n = count($items);

        return [
            'etat' => $n === 0
                ? ['tone' => 'green', 'message' => 'Plus rien à faire : tout a été réglé depuis.']
                : ['tone' => 'amber', 'message' => "Aujourd'hui : " . Rappels::resume($u) . '.'],
            'liste' => $n ? ['titre' => $n > 12 ? "Les 12 premiers sur {$n}" : 'À faire', 'items' => array_slice($items, 0, 12)] : null,
            'liens' => [['label' => 'Voir tous les rappels', 'url' => '/rappels']],
        ];
    }

    private static function clientsARelancer(): array
    {
        $clients = Rappels::relancer();
        $n = count($clients);
        $items = array_map(fn ($x) => [
            'titre' => $x['client'], 'sous_titre' => trim(($x['detail'] ?? '') . ', parti le ' . Carbon::parse($x['date'])->format('d/m/Y'), ', '),
            'valeur' => $x['telephone'] ?: null, 'url' => $x['client_url'], 'tone' => null,
        ], array_slice($clients, 0, 12));

        return [
            'etat' => $n === 0
                ? ['tone' => 'green', 'message' => 'Plus personne à relancer pour le moment.']
                : ['tone' => 'navy', 'message' => "{$n} client" . ($n > 1 ? 's' : '') . " de l'an dernier, sans nouvelle vente depuis " . Rappels::JOURS_SANS_VENTE . ' jours.'],
            'liste' => $items ? ['titre' => $n > 12 ? "Les 12 premiers sur {$n}" : 'À relancer', 'items' => $items] : null,
            'liens' => [['label' => 'Voir et relancer', 'url' => '/rappels#relancer']],
        ];
    }

    private static function ligne(string $label, ?string $valeur, ?string $tone = null): ?array
    {
        return $valeur === null || $valeur === '' ? null : ['label' => $label, 'valeur' => $valeur, 'tone' => $tone];
    }

    private static function money($v): string
    {
        return number_format((float) $v, 0, ',', ' ') . ' XOF';
    }

    private static function date($v): string
    {
        return $v ? Carbon::parse($v)->locale('fr')->isoFormat('D MMMM YYYY') : '—';
    }

    private static function statutReservation(?string $s): string
    {
        return ['en_attente' => 'En attente', 'confirmee' => 'Confirmée', 'annulee' => 'Annulée', 'brouillon' => 'Brouillon'][$s] ?? (string) $s;
    }
}
