<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\DemandeVisa;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\FactureEcheance;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Observers\PaiementObserver;
use App\Support\FactureFilters;
use App\Support\LignesFacturePdf;
use App\Support\TarifsPassagers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Facture unique d'un dossier.
 *
 * La facture du dossier (nature « groupe ») porte le numéro remis au client et une ligne par
 * achat. Les factures des achats restent dessous (groupe_id) : chacune garde son montant, son
 * reste et ses paiements, si bien que l'état des ventes, les places d'un voyage, les rappels
 * et les annulations restent justes achat par achat. Elles n'apparaissent plus nulle part
 * pour le client, ni dans les listes.
 *
 * Un paiement sur la facture du dossier est réparti sur les achats, le plus ancien d'abord ;
 * ses parts partagent un même `lot` et s'annulent ensemble.
 */
class FactureDossier
{
    /** Évite qu'un enregistrement fait ici ne relance le même travail. */
    private static bool $occupe = false;

    // ── Créer, défaire ──────────────────────────────────────────────────────

    /** Factures d'achat du dossier qui peuvent être regroupées (émises, hors pénalité, pas déjà regroupées). */
    public static function aRegrouper(Dossier $d, bool $verrou = false): Collection
    {
        return Facture::query()
            ->where(fn ($w) => $w
                ->whereIn('reservation_id', Reservation::query()->where('dossier_id', $d->id)->select('id'))
                ->orWhereIn('demande_visa_id', DemandeVisa::query()->where('dossier_id', $d->id)->select('id'))
                ->orWhereIn('inscription_id', Inscription::query()->where('dossier_id', $d->id)->select('id')))
            ->where('nature', Facture::DOSSIER)->whereNotIn('statut', FactureFilters::INACTIVES)->whereNull('groupe_id')
            ->when($verrou, fn ($q) => $q->lockForUpdate())
            ->orderBy('date_facture')->orderBy('id')->get();
    }

    /** Crée la facture du dossier : les réservations confirmées encore sans facture sont facturées d'abord. */
    public static function creer(Dossier $dossier, ?int $userId): Facture
    {
        return DB::transaction(function () use ($dossier, $userId) {
            $d = Dossier::whereKey($dossier->id)->lockForUpdate()->firstOrFail();
            if ($existante = $d->factureActive()) {
                EncaissementService::refus("Ce dossier a déjà sa facture ({$existante->numero}).");
            }
            Reservation::query()->where('dossier_id', $d->id)->where('statut', Reservation::STATUT_CONFIRME)->where('montant_total', '>', 0)
                ->whereDoesntHave('factures', fn ($f) => $f->where('statut', '!=', 'annule'))->get()
                ->each(fn (Reservation $r) => FacturationService::garantir($r));

            $lignes = self::aRegrouper($d, true);
            if ($lignes->count() < 2) {
                EncaissementService::refus($lignes->isEmpty()
                    ? "Aucun achat de ce dossier n'est encore facturé : confirmez d'abord une réservation ou une inscription."
                    : "Un seul achat de ce dossier est facturé : sa facture suffit. La facture du dossier se crée à partir de deux achats.");
            }

            self::$occupe = true;
            try {
                $g = Facture::create([
                    'agency_id' => $d->agency_id, 'dossier_id' => $d->id, 'numero' => Facture::generateNumero($d->agency_id),
                    'date_facture' => now()->toDateString(), 'montant_sous_total' => 0, 'montant_taxes' => 0, 'montant_total' => 0, 'montant_tva' => 0,
                    'statut' => 'emis', 'nature' => Facture::GROUPE,
                ]);
                foreach ($lignes as $f) {
                    self::accrocher($f, $g);
                }
            } finally {
                self::$occupe = false;
            }
            self::synchroniser($g);
            ActivityLog::record('created', "Facture {$g->numero} du dossier {$d->reference} : {$lignes->count()} achats regroupés", $d);

            return $g->fresh();
        });
    }

    /** Défait la facture du dossier : elle est annulée, chaque achat retrouve sa propre facture. */
    public static function degrouper(Facture $facture, ?string $motif, ?int $userId): void
    {
        DB::transaction(function () use ($facture, $motif, $userId) {
            $g = Facture::whereKey($facture->id)->lockForUpdate()->firstOrFail();
            if (! $g->estGroupe()) {
                EncaissementService::refus("Ce n'est pas une facture de dossier.");
            }
            if ($g->statut === 'annule') {
                EncaissementService::refus('Cette facture est déjà annulée.');
            }
            self::$occupe = true;
            try {
                foreach (Facture::where('groupe_id', $g->id)->lockForUpdate()->get() as $f) {
                    self::decrocher($f, $g);
                }
                FactureEcheance::where('facture_id', $g->id)->delete();
                $g->forceFill(['statut' => 'annule', 'motif_annulation' => $motif ?: 'Facture du dossier défaite', 'annulee_le' => now(), 'annulee_par' => $userId])->save();
            } finally {
                self::$occupe = false;
            }
            if ($d = $g->dossier) {
                ActivityLog::record('updated', "Facture {$g->numero} du dossier {$d->reference} annulée : chaque achat retrouve sa facture", $d);
            }
        });
    }

    /** Un achat entre dans un dossier : sa facture rejoint la facture du dossier, s'il y en a une. */
    public static function apresRattachement(Reservation|DemandeVisa|Inscription $achat): void
    {
        $cle = self::cleAchat($achat);
        $g = $achat->dossier_id ? self::groupeActifDuDossier((int) $achat->dossier_id) : null;
        foreach (Facture::where($cle, $achat->id)->get() as $f) {
            if ($f->groupe_id && (! $g || (int) $f->groupe_id !== (int) $g->id)) {
                self::detacher($f);
                $f->refresh();
            }
            if ($g && ! $f->groupe_id && self::regroupable($f)) {
                self::attacher($f, $g);
            }
        }
    }

    /** Une facture d'achat quitte la facture de son dossier (achat retiré du dossier). */
    public static function detacher(Facture $f): void
    {
        if (! $f->groupe_id) {
            return;
        }
        DB::transaction(function () use ($f) {
            $g = Facture::whereKey($f->groupe_id)->lockForUpdate()->first();
            self::$occupe = true;
            try {
                self::decrocher($f, $g);
            } finally {
                self::$occupe = false;
            }
            if ($g) {
                self::synchroniser($g);
            }
        });
    }

    private static function attacher(Facture $f, Facture $g): void
    {
        DB::transaction(function () use ($f, $g) {
            self::$occupe = true;
            try {
                self::accrocher($f, $g);
            } finally {
                self::$occupe = false;
            }
            self::synchroniser($g);
        });
    }

    /** La ligne entre dans la facture du dossier, avec ses échéances. */
    private static function accrocher(Facture $f, Facture $g): void
    {
        $f->forceFill(['groupe_id' => $g->id])->saveQuietly();
        $suivante = (int) FactureEcheance::where('facture_id', $g->id)->max('position');
        foreach (FactureEcheance::where('facture_id', $f->id)->orderBy('position')->get() as $e) {
            $e->update(['facture_id' => $g->id, 'facture_origine_id' => $f->id, 'position' => ++$suivante]);
        }
        Echeancier::renumeroter($g);
    }

    /** La ligne sort de la facture du dossier et reprend les échéances qu'elle y avait apportées. */
    private static function decrocher(Facture $f, ?Facture $g): void
    {
        $f->forceFill(['groupe_id' => null])->saveQuietly();
        if (! $g) {
            return;
        }
        $siennes = FactureEcheance::where('facture_id', $g->id)->where('facture_origine_id', $f->id)->orderBy('date_echeance')->orderBy('position')->get();
        foreach ($siennes->values() as $k => $e) {
            $e->update(['facture_id' => $f->id, 'facture_origine_id' => null, 'position' => $k + 1]);
        }
        if ($siennes->isNotEmpty()) {
            Echeancier::ajuster($f);
        }
        Echeancier::renumeroter($g);
    }

    // ── Garder la facture du dossier juste ──────────────────────────────────

    /** Après chaque enregistrement d'une facture (voir Facture::booted). */
    public static function apresEnregistrement(Facture $f): void
    {
        // Paiement en plusieurs fois : le solde suit le montant ; une facture annulée n'a plus d'échéances
        if ($f->wasChanged('montant_total') || ($f->wasChanged('statut') && $f->statut === 'annule')) {
            Echeancier::ajuster($f);
        }
        if (self::$occupe || $f->estGroupe()) {
            return;
        }
        $ancien = $f->wasChanged('groupe_id') ? (int) $f->getOriginal('groupe_id') : 0;

        // Un achat du dossier facturé après coup (ou dont le devis est confirmé) rejoint la facture du dossier
        if (! $f->groupe_id && ($f->wasRecentlyCreated || $f->wasChanged(['statut', 'nature'])) && self::regroupable($f)) {
            if ($g = self::groupeActifPourAchat($f)) {
                self::attacher($f, $g);

                return;
            }
        }
        if ($f->groupe_id && ($f->wasRecentlyCreated || $f->wasChanged(['montant_total', 'montant_sous_total', 'montant_taxes', 'statut', 'nature', 'groupe_id']))) {
            if ($g = Facture::find($f->groupe_id)) {
                self::synchroniser($g);
            }
        }
        if ($ancien && $ancien !== (int) $f->groupe_id && ($g = Facture::find($ancien))) {
            self::synchroniser($g);
        }
    }

    /**
     * Montant de la facture du dossier = ses lignes actives. Sans plus aucune ligne active
     * (tous les achats annulés), elle est annulée à son tour.
     */
    public static function synchroniser(Facture $g): void
    {
        if (! $g->estGroupe() || $g->statut === 'annule') {
            return;
        }
        $actives = Facture::where('groupe_id', $g->id)->whereNotIn('statut', FactureFilters::INACTIVES)->get();
        self::$occupe = true;
        try {
            if ($actives->isEmpty()) {
                $g->forceFill(['statut' => 'annule', 'montant_total' => 0, 'montant_sous_total' => 0, 'montant_taxes' => 0, 'montant_tva' => 0, 'tva_taux' => null,
                    'motif_annulation' => 'Plus aucun achat facturé dans ce dossier', 'annulee_le' => now()])->save();
                FactureEcheance::where('facture_id', $g->id)->delete();

                return;
            }
            $g->forceFill([
                'montant_total'      => round((float) $actives->sum('montant_total'), 2),
                'montant_taxes'      => round((float) $actives->sum('montant_taxes'), 2),
                'montant_sous_total' => round((float) $actives->sum('montant_sous_total'), 2),
                'montant_tva'        => round((float) $actives->sum('montant_tva'), 2),
                // Un seul taux dans le dossier : il s'affiche ; sinon chaque ligne garde le sien
                'tva_taux'           => ($taux = $actives->filter(fn ($f) => (float) $f->montant_tva > 0)->pluck('tva_taux')->unique()->values())->count() === 1 ? $taux[0] : null,
            ])->save();
        } finally {
            self::$occupe = false;
        }
        Echeancier::ajuster($g);
        PaiementObserver::syncStatut($g);
    }

    // ── Argent ──────────────────────────────────────────────────────────────

    /** Ids dont les paiements comptent pour cette facture : elle-même, et ses lignes si c'est une facture de dossier. */
    public static function ids(Facture $f): array
    {
        return $f->estGroupe() ? [$f->id, ...Facture::where('groupe_id', $f->id)->pluck('id')->all()] : [$f->id];
    }

    /** Encaissé net (paiements reçus moins ce qui a été rendu), lignes comprises. */
    public static function paye(Facture $f, bool $verrou = false): float
    {
        return round((float) Paiement::whereIn('facture_id', self::ids($f))->where('statut', 'recu')
            ->when($verrou, fn ($q) => $q->lockForUpdate())->get(['id', 'montant'])->sum('montant'), 2);
    }

    /**
     * Encaisser sur la facture du dossier : le montant est réparti sur les lignes, la plus
     * ancienne d'abord, en parts qui partagent un même lot. Une seule notification.
     */
    public static function encaisser(Facture $groupe, array $d, ?int $userId): Paiement
    {
        return DB::transaction(function () use ($groupe, $d, $userId) {
            $g = Facture::whereKey($groupe->id)->lockForUpdate()->firstOrFail();
            if ($g->statut === 'annule') {
                EncaissementService::refus('Cette facture est annulée.');
            }
            $lignes = Facture::where('groupe_id', $g->id)->whereNotIn('statut', FactureFilters::INACTIVES)
                ->orderBy('date_facture')->orderBy('id')->lockForUpdate()->get();
            $montant = round((float) $d['montant'], 2);
            $statut = $d['statut'] ?? 'recu';
            $reste = max(0, round((float) $g->montant_total - self::paye($g, true), 2));
            if ($montant > $reste + EncaissementService::EPS) {
                EncaissementService::refus($reste <= EncaissementService::EPS ? 'Cette facture est déjà soldée.' : 'Ce montant dépasse le reste à payer (' . EncaissementService::money($reste) . ').',
                    ['code' => 'trop_percu', 'reste' => $reste]);
            }
            self::refuserDouble($lignes->pluck('id')->all(), $montant, $d['mode_paiement'], $d['reference'] ?? null);

            $parts = [];
            $aRepartir = $montant;
            foreach ($lignes as $f) {
                if ($aRepartir <= EncaissementService::EPS) {
                    break;
                }
                $libre = round((float) $f->montant_total - EncaissementService::paye($f), 2);
                if ($libre <= EncaissementService::EPS || self::ferme($f)) {
                    continue;
                }
                $parts[] = [$f, $part = round(min($libre, $aRepartir), 2)];
                $aRepartir = round($aRepartir - $part, 2);
            }
            if ($aRepartir > EncaissementService::EPS) {
                EncaissementService::refus('Les achats encore ouverts de ce dossier ne peuvent recevoir que ' . EncaissementService::money($montant - $aRepartir) . '.',
                    ['code' => 'trop_percu', 'reste' => round($montant - $aRepartir, 2)]);
            }

            $lot = (string) Str::uuid();
            $tete = null;
            $silence = PaiementObserver::$silencieux;
            PaiementObserver::$silencieux = true;
            try {
                foreach ($parts as [$f, $part]) {
                    $p = $f->paiements()->create([
                        'lot' => $lot, 'montant' => $part, 'mode_paiement' => $d['mode_paiement'], 'reference' => ($d['reference'] ?? null) ?: null,
                        'statut' => $statut, 'date_paiement' => ($d['date_paiement'] ?? null) ?: now()->toDateString(), 'notes' => ($d['notes'] ?? null) ?: null,
                    ] + EncaissementService::lienVersement($d));
                    if ($p->mode_paiement === Paiement::MODE_AVOIR && $statut === 'recu') {
                        AvoirService::consumeForFacture($f, $part, $userId, $p->id);
                    }
                    $tete ??= $p;
                }
            } finally {
                PaiementObserver::$silencieux = $silence;
            }
            $avant = (string) $g->statut;
            [, $apres] = PaiementObserver::syncStatut($g->fresh());
            if (! $silence && $statut === 'recu') {
                PaiementObserver::notifierPaiement($g, $montant, [(string) $d['mode_paiement']], $tete->id, $avant, $apres);
            }

            return self::avecMontantDuLot($tete);
        });
    }

    /** Le paiement présenté comme un tout : montant du lot entier, facture du dossier. */
    public static function avecMontantDuLot(Paiement $p): Paiement
    {
        if (! $p->lot) {
            return $p;
        }
        $parts = Paiement::where('lot', $p->lot)->orderBy('id')->get();
        $vue = clone $parts->first();
        $vue->montant = round((float) $parts->sum('montant'), 2);
        $vue->setAttribute('parts', $parts->count());

        return $vue;
    }

    /** Toutes les parts du lot de ce paiement (le paiement seul s'il n'est pas réparti). */
    public static function parts(Paiement $p): Collection
    {
        return $p->lot ? Paiement::where('lot', $p->lot)->orderBy('id')->get() : collect([$p]);
    }

    /**
     * Paiements d'une facture de dossier, comme le client les voit : un paiement réparti
     * n'apparaît qu'une fois, avec son montant entier.
     */
    public static function paiementsVus(Facture $g): Collection
    {
        $tous = Paiement::whereIn('facture_id', self::ids($g))->with('user:id,nom,prenom')->orderBy('id')->get();

        return $tous->groupBy(fn (Paiement $p) => $p->lot ?: 'p' . $p->id)->map(function (Collection $parts) {
            $p = $parts->first();
            if ($parts->count() === 1 && ! $p->lot) {
                return $p;
            }
            $vue = clone $p;
            $vue->montant = round((float) $parts->sum('montant'), 2);
            $vue->setAttribute('parts', $parts->count());

            return $vue;
        })->values();
    }

    /** Lignes de la facture du dossier, pour l'écran et le PDF. */
    public static function lignes(Facture $g): Collection
    {
        return Facture::where('groupe_id', $g->id)
            ->with(['reservation.participants', 'reservation.flightDetails', 'reservation.hotelDetails', 'reservation.carDetails', 'reservation.assuranceDetails',
                'reservation.produit', 'reservation.forfait', 'demandeVisa.demandeurs', 'inscription.depart.voyage', 'paiements'])
            ->orderBy('date_facture')->orderBy('id')->get()
            ->map(function (Facture $f) {
                $paye = round((float) $f->paiements->where('statut', 'recu')->sum('montant'), 2);
                $inactive = in_array($f->statut, FactureFilters::INACTIVES, true);
                [$type, $id, $reference, $libelle, $lien] = self::decrire($f);

                return [
                    'facture_id' => $f->id, 'type' => $type, 'id' => $id, 'reference' => $reference, 'libelle' => $libelle, 'lien' => $lien,
                    'penalite' => $f->nature === Facture::PENALITE, 'annulee' => $f->statut === 'annule',
                    'montant' => round((float) $f->montant_total, 2), 'tva' => round((float) $f->montant_tva, 2), 'paye' => $paye,
                    // Billets à des tarifs différents : le prix de chacun (jamais l'achat ni les frais)
                    'passagers' => $f->nature !== Facture::PENALITE && $f->reservation
                        && ($prix = TarifsPassagers::prix($f->reservation, (float) $f->montant_total - (float) $f->montant_tva)) ? LignesFacturePdf::passagers($f->reservation, $prix) : [],
                    'reste' => $inactive ? 0.0 : round(max(0, (float) $f->montant_total - $paye), 2),
                ];
            });
    }

    /** [type, id, référence, libellé, lien] de l'achat d'une ligne. */
    public static function decrire(Facture $f): array
    {
        if ($r = $f->reservation) {
            $v = $r->flightDetails;
            $detail = match ($r->type) {
                'billet_avion' => trim(implode(' - ', array_filter([$v?->ville_depart, $v?->ville_arrivee]))) ?: $v?->compagnie,
                'hotel'        => $r->hotelDetails?->etablissement,
                'voiture'      => $r->carDetails?->vehicule,
                'assurance'    => $r->assuranceDetails?->libelle,
                default        => $r->forfait?->nom ?? $r->produit?->nom,
            };
            $libelle = implode(', ', array_filter([$r->type_label, $detail]));

            return ['reservation', $r->id, $r->reference, ($f->nature === Facture::PENALITE ? "Pénalité d'annulation, " : '') . $libelle, "/reservations/{$r->id}"];
        }
        if ($v = $f->demandeVisa) {
            $n = $v->demandeurs->count();

            return ['visa', $v->id, $v->reference, trim('Visa ' . $v->pays_destination) . ($n > 1 ? ", {$n} demandeurs" : ''), "/visas/{$v->id}"];
        }
        if ($i = $f->inscription) {
            return ['inscription', $i->id, $i->reference, ($i->statut === Inscription::ANNULEE ? "Pénalité d'annulation, " : '') . $i->intitule(), "/inscriptions/{$i->id}"];
        }

        return [null, null, $f->numero, 'Prestation', null];
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    public static function groupeActifDuDossier(int $dossierId): ?Facture
    {
        return Facture::where('dossier_id', $dossierId)->where('nature', Facture::GROUPE)->where('statut', '!=', 'annule')->latest('id')->first();
    }

    private static function groupeActifPourAchat(Facture $f): ?Facture
    {
        $achat = $f->reservation ?? $f->demandeVisa ?? $f->inscription;

        return $achat?->dossier_id ? self::groupeActifDuDossier((int) $achat->dossier_id) : null;
    }

    private static function regroupable(Facture $f): bool
    {
        return $f->nature === Facture::DOSSIER && ! in_array($f->statut, FactureFilters::INACTIVES, true)
            && ($f->reservation_id || $f->demande_visa_id || $f->inscription_id);
    }

    /** Une ligne dont l'achat est annulé ne reçoit plus d'argent (sauf sa pénalité). */
    private static function ferme(Facture $f): bool
    {
        $annule = $f->reservation?->statut === Reservation::STATUT_ANNULE || $f->demandeVisa?->statut === DemandeVisa::STATUT_ANNULE;

        return ($annule && $f->nature !== Facture::PENALITE) || $f->inscription?->statut === Inscription::ATTENTE;
    }

    private static function cleAchat(Reservation|DemandeVisa|Inscription $a): string
    {
        return match (true) {
            $a instanceof Reservation => 'reservation_id',
            $a instanceof DemandeVisa => 'demande_visa_id',
            default                   => 'inscription_id',
        };
    }

    /** Un double clic sur la facture du dossier : même montant total, même mode, il y a moins de 30 secondes. */
    private static function refuserDouble(array $lignes, float $montant, string $mode, ?string $reference): void
    {
        $double = Paiement::query()->whereIn('facture_id', $lignes)->whereNotNull('lot')->where('mode_paiement', $mode)
            ->where('reference', $reference ?: null)->where('statut', '!=', 'annule')->where('created_at', '>=', now()->subSeconds(30))
            ->groupBy('lot')->havingRaw('abs(sum(montant) - ?) < 0.01', [$montant])->pluck('lot')->isNotEmpty();
        if ($double) {
            EncaissementService::refus("Ce paiement vient déjà d'être enregistré. Si c'est bien un second versement identique, attendez une minute ou indiquez sa référence.", ['code' => 'paiement_identique']);
        }
    }
}
