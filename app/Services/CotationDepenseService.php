<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Cotation;
use App\Models\Depense;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\VoyageDepart;

/**
 * Quand une cotation acceptée devient une inscription, ses coûts deviennent des
 * dépenses « à payer » du départ privé : le bénéfice ne se réduit pas au prix de
 * vente. Elles restent modifiables (le prix réel du fournisseur peut différer) et
 * les impayées disparaissent si l'inscription (ou, pour les anciennes cotations, la
 * réservation) est annulée.
 *
 * Les imprévus (provision) et les frais de dossier (recette de l'agence) ne sont
 * pas des dépenses.
 */
class CotationDepenseService
{
    public const SOURCE = 'cotation';

    private const CATEGORIES = [
        'Transport' => 'transport', 'Transfert' => 'transport', 'Hébergement' => 'hotel_externe',
    ];

    /** @param array<int, int> $parLigne rempli avec la dépense créée pour chaque ligne de la cotation */
    public static function creer(Cotation $cotation, VoyageDepart $depart, Inscription $inscription, array &$parLigne = []): int
    {
        // Sans le module Dépenses, l'agence ne pourrait ni les voir ni les régler
        if (! Agency::find($cotation->agency_id)?->hasModule('suppliers_expenses')) {
            return 0;
        }

        // Montant de chaque ligne dans la formule choisie (nuits, chambres, véhicules, euros compris)
        $calcul = $cotation->calcul();
        $n = 0;
        foreach ($cotation->lignes->values() as $i => $l) {
            $montant = $calcul['montants'][$i] ?? null;
            if ($montant === null) {
                continue; // ligne d'une autre formule
            }
            $depense = self::ajouter($cotation, $depart, $inscription, [
                'libelle'         => $l->prestation,
                'categorie'       => self::CATEGORIES[$l->categorie] ?? 'autre',
                'fournisseur_nom' => $l->fournisseur,
                'montant'         => $montant,
            ]);
            if ($depense) {
                $parLigne[$i] = $depense->id;
                $n++;
            }
        }
        $commission = self::ajouter($cotation, $depart, $inscription, [
            'libelle' => "Commission de l'apporteur", 'categorie' => 'autre', 'fournisseur_nom' => null, 'montant' => $calcul['commission'],
        ]);

        return $n + ($commission ? 1 : 0);
    }

    /** Inscription d'un voyage sur mesure annulée : on retire du départ ce qui n'a pas été payé. */
    public static function retirerImpayeesDuDepart(int $agencyId, int $departId): void
    {
        Depense::query()->withoutGlobalScopes()
            ->where('agency_id', $agencyId)->where('depart_id', $departId)
            ->whereIn('source', [self::SOURCE, PrestationsDepart::SOURCE])->where('statut', 'en_attente')
            ->get()->each->delete();
    }

    /** Réservation annulée ou supprimée : on retire ce qui n'a pas été payé. */
    public static function retirerImpayees(Reservation $r): void
    {
        Depense::query()->withoutGlobalScopes()
            ->where('agency_id', $r->agency_id)->where('reservation_id', $r->id)
            ->where('source', self::SOURCE)->where('statut', 'en_attente')
            ->get()->each->delete();
    }

    private static function ajouter(Cotation $c, VoyageDepart $depart, Inscription $i, array $d): ?Depense
    {
        $montant = round((float) $d['montant'], 2);
        if ($montant <= 0) {
            return null;
        }
        $depense = new Depense([
            'agency_id'       => $c->agency_id,
            'depart_id'       => $depart->id,
            'date_depense'    => now()->toDateString(),
            'categorie'       => $d['categorie'],
            'libelle'         => mb_substr($d['libelle'] . ', ' . $i->reference, 0, 255),
            'fournisseur_nom' => $d['fournisseur_nom'],
            'reference'       => $c->reference,
            'montant'         => $montant,
            'statut'          => 'en_attente',
            'notes'           => "Coût prévu dans la cotation {$c->reference}. À ajuster au prix réel du fournisseur.",
        ]);
        $depense->source = self::SOURCE;
        $depense->save();

        return $depense;
    }
}
