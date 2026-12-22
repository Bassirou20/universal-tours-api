<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\DemandeVisa;
use App\Models\Depense;
use App\Models\Fournisseur;
use App\Models\Reservation;
use App\Support\Tenant;
use Illuminate\Support\Carbon;

/**
 * TVA à reverser (2026-12-22). La TVA facturée au client n'est pas à l'agence : elle la doit
 * à l'État. Chaque vente avec TVA (réservation confirmée, demande de visa) tient donc à jour
 * une dépense « TVA à reverser » (source = tva) :
 *  - au fournisseur de la TVA de l'agence, le Trésor public s'il n'en a pas choisi d'autre
 *    (créé au besoin, type « Impôts et taxes ») ;
 *  - statut « à régler » à la création, mis « payée » par l'agence quand elle déclare ;
 *  - montant suivant la vente ; statut, mode, date et notes saisis à la main sont gardés ;
 *  - absente tant que la réservation est un devis ; retirée si la vente est annulée,
 *    supprimée ou n'a plus de TVA, sauf si elle est déjà payée (l'argent est parti).
 */
class TvaDepenseService
{
    public const SOURCE = 'tva';
    public const CATEGORIE = 'tva';
    public const FOURNISSEUR_PAR_DEFAUT = 'Trésor public';

    public static function syncReservation(Reservation $r): ?Depense
    {
        $tva = round((float) ($r->montant_tva ?? 0), 2);
        $due = $tva > 0 && ! $r->trashed() && ! in_array($r->statut, [Reservation::STATUT_ANNULE, Reservation::STATUT_EN_ATTENTE], true);

        return self::tenir(
            fn () => self::requete((int) $r->agency_id)->where('reservation_id', $r->id),
            $due ? $tva : 0,
            ['reservation_id' => $r->id],
            (int) $r->agency_id,
            $r->reference,
            $r->created_at,
        );
    }

    public static function syncVisa(DemandeVisa $d): ?Depense
    {
        $tva = round((float) ($d->montant_tva ?? 0), 2);
        $due = $tva > 0 && ! $d->trashed() && $d->statut !== DemandeVisa::STATUT_ANNULE;

        return self::tenir(
            fn () => self::requete((int) $d->agency_id)->where('demande_visa_id', $d->id),
            $due ? $tva : 0,
            ['demande_visa_id' => $d->id],
            (int) $d->agency_id,
            $d->reference,
            $d->created_at,
        );
    }

    /** Nom du fournisseur de la TVA de l'agence (le Trésor public par défaut, créé au besoin). */
    public static function fournisseur(int $agencyId): string
    {
        $agence = Agency::find($agencyId);
        $choisi = $agence?->tva_fournisseur_id
            ? Fournisseur::withoutGlobalScopes()->where('agency_id', $agencyId)->find($agence->tva_fournisseur_id)
            : null;
        if ($choisi) {
            return $choisi->nom;
        }
        $tresor = Fournisseur::withoutGlobalScopes()->where('agency_id', $agencyId)
            ->whereRaw('LOWER(TRIM(nom)) = ?', [mb_strtolower(self::FOURNISSEUR_PAR_DEFAUT)])->first();
        if (! $tresor) {
            $tresor = new Fournisseur(['nom' => self::FOURNISSEUR_PAR_DEFAUT, 'type' => 'impots']);
            $tresor->agency_id = $agencyId;
            $tresor->saveQuietly();
        }

        return $tresor->nom;
    }

    /**
     * Reprise de l'historique : les ventes avec TVA déjà enregistrées reçoivent leur dépense
     * (idempotent : relancer ne crée pas de doublon).
     *
     * @return int nombre de dépenses de TVA existantes à la fin
     */
    public static function syncAll(?int $agencyId = null): int
    {
        $total = 0;
        $agences = Agency::query()->when($agencyId, fn ($q) => $q->whereKey($agencyId))->pluck('id');
        foreach ($agences as $id) {
            Tenant::set((int) $id, false);
            try {
                Depense::withoutEvents(function () use (&$total) {
                    Reservation::query()->withTrashed()->where('montant_tva', '>', 0)->chunkById(200, function ($lot) use (&$total) {
                        foreach ($lot as $r) {
                            $total += self::syncReservation($r) ? 1 : 0;
                        }
                    });
                    DemandeVisa::query()->withTrashed()->where('montant_tva', '>', 0)->chunkById(200, function ($lot) use (&$total) {
                        foreach ($lot as $d) {
                            $total += self::syncVisa($d) ? 1 : 0;
                        }
                    });
                });
            } finally {
                Tenant::reset();
            }
        }

        return $total;
    }

    private static function tenir(\Closure $requete, float $montant, array $lien, int $agencyId, ?string $reference, $date): ?Depense
    {
        $existante = $requete()->first();
        if ($montant <= 0) {
            // Déjà payée : l'argent est parti, la ligne reste comme trace de la déclaration
            if ($existante && $existante->statut !== 'paye') {
                $existante->delete();
            }

            return null;
        }

        $valeurs = [
            'categorie' => self::CATEGORIE,
            'libelle'   => mb_substr(implode(', ', array_filter(['TVA à reverser', $reference])), 0, 255),
            'reference' => $reference,
            'montant'   => $montant,
        ];
        if ($existante) {
            $existante->fill($valeurs);
            if ($existante->isDirty()) {
                $existante->save();
            }

            return $existante;
        }

        $depense = new Depense($valeurs + $lien + [
            'agency_id'       => $agencyId,
            'fournisseur_nom' => mb_substr(self::fournisseur($agencyId), 0, 150),
            'date_depense'    => Carbon::parse($date ?? now())->toDateString(),
            'statut'          => 'en_attente',
            'notes'           => 'TVA facturée au client, à reverser à l’État. Enregistrée automatiquement ; passez-la « payée » une fois déclarée.',
        ]);
        $depense->source = self::SOURCE;
        $depense->save();

        return $depense;
    }

    private static function requete(int $agencyId)
    {
        return Depense::query()->withoutGlobalScopes()->where('agency_id', $agencyId)->where('source', self::SOURCE);
    }
}
