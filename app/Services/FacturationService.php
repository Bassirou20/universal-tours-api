<?php

namespace App\Services;

use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Reservation;
use App\Observers\PaiementObserver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Factures des réservations et des visas : une seule facture active par dossier, dont le
 * montant suit le prix, et une annulation qui rend l'argent exactement une fois.
 */
class FacturationService
{
    /** Vrai pendant une annulation gérée ici : l'observateur n'a rien à refaire. */
    public static bool $annulation = false;

    /** Facture active du dossier (jamais une pénalité). */
    public static function principale(Reservation $r, bool $verrou = false): ?Facture
    {
        return Facture::where('reservation_id', $r->id)->where('nature', Facture::DOSSIER)->where('statut', '!=', 'annule')
            ->when($verrou, fn ($q) => $q->lockForUpdate())->get()
            // Anciens doubles : celle qui a reçu de l'argent
            ->sortByDesc(fn (Facture $f) => [(float) $f->paiements()->where('statut', 'recu')->sum('montant'), $f->id])->first();
    }

    /** La facture de la réservation, créée au besoin. Deux demandes simultanées n'en créent qu'une. */
    public static function garantir(Reservation $reservation, bool $emettre = true): Facture
    {
        return DB::transaction(function () use ($reservation, $emettre) {
            $r = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($r->statut === Reservation::STATUT_ANNULE) {
                EncaissementService::refus('Cette réservation est annulée : elle ne peut plus être facturée ni encaissée.');
            }
            $f = self::principale($r, true) ?? $r->factures()->create([
                'agency_id' => $r->agency_id, 'numero' => Facture::generateNumero($r->agency_id), 'date_facture' => now()->toDateString(),
                'montant_sous_total' => (float) ($r->montant_sous_total ?? $r->montant_total ?? 0), 'montant_taxes' => (float) ($r->montant_taxes ?? 0),
                'montant_total' => (float) ($r->montant_total ?? 0), 'tva_taux' => (float) $r->montant_tva > 0 ? $r->tva_taux : null,
                'montant_tva' => (float) $r->montant_tva, 'statut' => 'brouillon', 'nature' => Facture::DOSSIER,
            ]);
            if ($emettre && $f->statut === 'brouillon') {
                $f->update(['statut' => 'emis']);
                PaiementObserver::syncStatut($f);
            }

            return $f;
        });
    }

    /** Facture sur laquelle encaisser : celle du dossier, sinon une pénalité encore due. */
    public static function aEncaisser(Reservation $r): Facture
    {
        $du = fn (?Facture $f) => $f && (float) $f->montant_total - EncaissementService::paye($f) > EncaissementService::EPS;
        $principale = $r->statut === Reservation::STATUT_ANNULE ? null : self::garantir($r);
        if ($principale && $du($principale)) {
            return $principale;
        }
        $penalite = Facture::where('reservation_id', $r->id)->where('nature', Facture::PENALITE)->where('statut', '!=', 'annule')->orderBy('id')->get()->first($du);

        return $penalite ?? $principale ?? self::garantir($r);
    }

    /** Baisser le prix sous ce que le client a déjà payé n'a pas de sens : il faut d'abord rendre la différence. */
    public static function verifierPrix(Reservation $r, float $prix): void
    {
        if ($r->statut === Reservation::STATUT_ANNULE || ! ($f = self::principale($r))) {
            return;
        }
        $paye = EncaissementService::paye($f);
        if ($paye > $prix + EncaissementService::EPS) {
            EncaissementService::refus('Le client a déjà payé ' . EncaissementService::money($paye) . ' : le prix ne peut pas descendre en dessous. Annulez d\'abord une partie de ses paiements.');
        }
    }

    /** La facture suit le prix de sa réservation. */
    public static function suivrePrix(Reservation $r): void
    {
        if ($r->statut === Reservation::STATUT_ANNULE || ! ($f = self::principale($r, true))) {
            return;
        }
        $total = (float) $r->montant_total;
        $taxes = (float) $r->montant_taxes;
        $tva = (float) $r->montant_tva;
        $f->update(['montant_total' => $total, 'montant_taxes' => $taxes, 'montant_tva' => $tva, 'tva_taux' => $tva > 0 ? $r->tva_taux : null,
            'montant_sous_total' => abs((float) $r->montant_sous_total + $taxes + $tva - $total) < 0.5 ? (float) $r->montant_sous_total : $total - $taxes - $tva]);
        PaiementObserver::syncStatut($f);
    }

    /**
     * Annule une réservation. Ce que le client a payé au-delà de la pénalité lui est rendu
     * (avoir ou remboursement) ; sa facture ne porte plus que la pénalité.
     *
     * @return array{facture_id: ?int, avoir_id: ?int, rendu: float}
     */
    public static function annulerReservation(Reservation $reservation, array $d, ?int $userId): array
    {
        return DB::transaction(function () use ($reservation, $d, $userId) {
            $r = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($r->statut === Reservation::STATUT_ANNULE) {
                EncaissementService::refus('Cette réservation est déjà annulée.');
            }
            if ((float) ($d['penalite'] ?? 0) > (float) $r->montant_total + EncaissementService::EPS) {
                EncaissementService::refus('La pénalité ne peut pas dépasser le prix de la réservation (' . EncaissementService::money((float) $r->montant_total) . ').');
            }
            $fs = Facture::where('reservation_id', $r->id)->where('nature', Facture::DOSSIER)->where('statut', '!=', 'annule')->lockForUpdate()->get();
            if ($fs->isEmpty() && (float) ($d['penalite'] ?? 0) > EncaissementService::EPS) {
                $fs = collect([self::garantir($r)]);
            }
            $res = self::solder($fs, $d, $userId, "Annulation de la réservation {$r->reference}");
            self::$annulation = true;
            try {
                $reservation->update(['statut' => Reservation::STATUT_ANNULE]);
            } finally {
                self::$annulation = false;
            }

            return $res;
        });
    }

    /** Même règle pour une demande de visa. */
    public static function solderVisa(DemandeVisa $v, array $d, ?int $userId): array
    {
        if ((float) ($d['penalite'] ?? 0) > (float) $v->montant_total + EncaissementService::EPS) {
            EncaissementService::refus('La pénalité ne peut pas dépasser le prix de la demande (' . EncaissementService::money((float) $v->montant_total) . ').');
        }

        return self::solder($v->factures()->where('statut', '!=', 'annule')->lockForUpdate()->get(), $d, $userId, "Annulation de la demande de visa {$v->reference}");
    }

    /** @param Collection<int, Facture> $factures verrouillées */
    private static function solder(Collection $factures, array $d, ?int $userId, string $note): array
    {
        $penalite = round(max(0, (float) ($d['penalite'] ?? 0)), 2);
        $paye = $factures->mapWithKeys(fn (Facture $f) => [$f->id => EncaissementService::paye($f)]);
        $aRendre = round(max(0, $paye->sum() - $penalite), 2);
        $retour = $d['retour'] ?? null;
        if ($aRendre > EncaissementService::EPS && ! in_array($retour, ['avoir', 'remboursement'], true)) {
            EncaissementService::refus('Indiquez comment rendre ' . EncaissementService::money($aRendre) . ' au client : avoir ou remboursement.', ['code' => 'retour_requis', 'montant' => $aRendre]);
        }
        $motif = trim((string) ($d['motif'] ?? '')) ?: null;
        $factures = $factures->sortByDesc(fn (Facture $f) => [$paye[$f->id], $f->id])->values();
        $avoirId = $penaliteId = null;
        // L'argent déjà reçu paie d'abord la pénalité, facture par facture
        $resteP = $penalite;
        $garde = [];
        foreach ($factures as $f) {
            $garde[$f->id] = round(min(max(0, $paye[$f->id]), $resteP), 2);
            $resteP = round($resteP - $garde[$f->id], 2);
        }
        foreach ($factures as $k => $f) {
            if ($paye[$f->id] - $garde[$f->id] > EncaissementService::EPS) {
                $avoirId = EncaissementService::rendre($f, $paye[$f->id] - $garde[$f->id], $retour, $d['mode_remboursement'] ?? null, $userId, $note)?->id ?? $avoirId;
            }
            $f->refresh();
            // La part de pénalité pas encore payée reste due sur la première facture
            $total = round($garde[$f->id] + ($k === 0 ? $resteP : 0), 2);
            if ($total <= EncaissementService::EPS) {
                $f->update(['statut' => 'annule', 'motif_annulation' => $motif ?? $note, 'annulee_le' => now(), 'annulee_par' => $userId]);
                continue;
            }
            $f->update(['nature' => Facture::PENALITE, 'montant_sous_total' => $total, 'montant_taxes' => 0, 'montant_total' => $total, 'tva_taux' => null, 'montant_tva' => 0, 'motif_annulation' => $motif]
                + ($f->statut === 'brouillon' ? ['statut' => 'emis'] : []));
            PaiementObserver::syncStatut($f);
            $penaliteId ??= $f->id;
        }

        return ['facture_id' => $penaliteId, 'avoir_id' => $avoirId, 'rendu' => $aRendre];
    }

    /** Avant d'effacer une réservation : jamais s'il y a eu de l'argent. */
    public static function avantSuppression(Reservation $r): void
    {
        $fs = Facture::where('reservation_id', $r->id)->lockForUpdate()->get();
        if (\App\Models\Paiement::whereIn('facture_id', $fs->pluck('id'))->where('statut', '!=', 'annule')->exists()) {
            EncaissementService::refus('Cette réservation a des paiements : annulez-la au lieu de la supprimer.');
        }
        $fs->where('statut', '!=', 'annule')->each(fn (Facture $f) => $f->update(['statut' => 'annule', 'motif_annulation' => 'Réservation supprimée', 'annulee_le' => now(), 'annulee_par' => auth()->id()]));
    }
}
