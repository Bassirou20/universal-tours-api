<?php

namespace App\Services;

use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Participant;
use App\Models\Reservation;
use App\Support\Tva;
use Illuminate\Support\Facades\DB;

/**
 * Le prix d'achat d'une vente, complété après coup par le comptable ou un responsable. Le prix
 * payé par le client ne bouge jamais : seuls changent l'achat et ce qui reste à l'agence (ses
 * frais, et la TVA prise dessus quand l'agence l'applique).
 */
class PrixAchat
{
    /** Vente dont le prix d'achat n'est pas connu : aucune marge visible, et personne ne l'a confirmé. */
    public const SQL_INCONNU = '(reservations.achat_confirme_le IS NULL AND COALESCE(reservations.montant_taxes, 0) <= 0'
        . ' AND (COALESCE(reservations.montant_sous_total, 0) <= 0 OR ABS(COALESCE(reservations.montant_sous_total, 0) - COALESCE(reservations.montant_total, 0)) < 1))';
    /** Visa : tout le prix en frais consulaires, ou aucun détail. */
    public const SQL_VISA_INCONNU = '(demandes_visa.achat_confirme_le IS NULL AND COALESCE(demandes_visa.frais_service, 0) <= 0)';

    public static function inconnu(Reservation $r): bool
    {
        $achat = (float) $r->montant_sous_total;

        return ! $r->achat_confirme_le && (float) $r->montant_taxes <= 0 && ($achat <= 0 || abs($achat - (float) $r->montant_total) < 1);
    }

    public static function visaInconnu(DemandeVisa $v): bool
    {
        return ! $v->achat_confirme_le && (float) $v->frais_service <= 0;
    }

    /**
     * Billet dont chaque passager a son tarif : leur prix d'achat se donne un par un.
     *
     * @return \Illuminate\Support\Collection<int, Participant>
     */
    public static function passagers(Reservation $r): \Illuminate\Support\Collection
    {
        $p = $r->type === Reservation::TYPE_BILLET_AVION
            ? $r->participants()->where('role', 'passenger')->orderBy('id')->get() : collect();

        return $p->count() > 1 && $p->every(fn (Participant $x) => $x->prix_achat !== null) ? $p : collect();
    }

    /** @param array{prix_achat?: float|null, passagers?: array<int, array{id: int, prix_achat: float}>|null} $d */
    public static function reservation(Reservation $reservation, array $d): Reservation
    {
        return DB::transaction(function () use ($reservation, $d) {
            $r = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($r->statut === Reservation::STATUT_ANNULE) {
                EncaissementService::refus("Cette réservation est annulée : son prix d'achat n'entre plus dans les comptes.");
            }
            $taux = (float) ($r->tva_taux ?? 0);
            $total = (float) $r->montant_total;
            $passagers = self::passagers($r);
            if ($passagers->isNotEmpty()) {
                $saisis = collect($d['passagers'] ?? [])->mapWithKeys(fn ($p) => [(int) $p['id'] => round((float) $p['prix_achat'], 2)]);
                if ($passagers->contains(fn (Participant $p) => ! $saisis->has($p->id))) {
                    EncaissementService::refus("Chaque passager de ce billet a son tarif : indiquez le prix d'achat de chacun.");
                }
                foreach ($passagers as $p) {
                    // Ce que ce passager paie, TVA comprise, reste le même
                    $prix = (float) $p->prix_achat + (float) $p->frais * (1 + $taux / 100);
                    self::verifier($saisis[$p->id], $prix, trim("{$p->prenom} {$p->nom}"));
                    $p->fill(['prix_achat' => $saisis[$p->id], 'frais' => round(max(0, $prix - $saisis[$p->id]) / (1 + $taux / 100), 2)]);
                }
                $achat = round((float) $passagers->sum(fn (Participant $p) => (float) $p->prix_achat), 2);
            } else {
                $achat = round((float) ($d['prix_achat'] ?? 0), 2);
            }
            self::verifier($achat, $total);
            [$frais, $tva] = self::partage($total - $achat, $taux);
            if ($passagers->isNotEmpty()) {
                // Les centimes de l'arrondi vont au dernier passager : la somme des tarifs reste le prix de la vente
                $dernier = $passagers->last();
                $dernier->frais = round((float) $dernier->frais + $frais - (float) $passagers->sum(fn (Participant $p) => (float) $p->frais), 2);
                $passagers->each->save();
            }
            $r->prixConserve = true;
            $r->forceFill(['montant_sous_total' => $achat, 'montant_taxes' => $frais, 'montant_tva' => $tva, 'achat_confirme_le' => now()])->save();
            $r->prixConserve = false;

            return $r->fresh();
        });
    }

    /** Prix d'achat d'un visa, pour un demandeur (frais consulaires, centre de visa). */
    public static function visa(DemandeVisa $demande, float $achat): DemandeVisa
    {
        return DB::transaction(function () use ($demande, $achat) {
            $v = DemandeVisa::whereKey($demande->id)->lockForUpdate()->firstOrFail();
            if ($v->statut === DemandeVisa::STATUT_ANNULE) {
                EncaissementService::refus("Cette demande de visa est annulée : son prix d'achat n'entre plus dans les comptes.");
            }
            $n = max(1, $v->demandeurs()->count());
            $achat = round($achat, 2);
            self::verifier($achat, (float) $v->montant_total / $n, $n > 1 ? 'chaque demandeur' : null);
            [$frais, $tva] = self::partage((float) $v->montant_total - $achat * $n, (float) ($v->tva_taux ?? 0));
            $v->forceFill(['frais_consulaires' => $achat, 'frais_service' => round($frais / $n, 2), 'montant_tva' => $tva, 'achat_confirme_le' => now()])->save();
            // Sa facture garde le même total ; seul le détail interne suit
            $v->factures()->where('nature', Facture::DOSSIER)->where('statut', '!=', 'annule')->get()->each(fn (Facture $f) => $f->update($v->montantsFacture()));

            return $v->fresh();
        });
    }

    private static function verifier(float $achat, float $prix, ?string $qui = null): void
    {
        if ($achat > $prix + 0.5) {
            EncaissementService::refus("Le prix d'achat (" . EncaissementService::money($achat) . ') dépasse le prix payé par ' . ($qui ?: 'le client') . ' ('
                . EncaissementService::money($prix) . "). Vérifiez le montant ; si c'est le prix de vente qui est faux, un agent ou un responsable le corrige sur la vente.");
        }
    }

    /**
     * Ce que le client paie en plus de l'achat, partagé entre les frais et leur TVA, sans que leur
     * somme change d'un franc.
     *
     * @return array{0: float, 1: float} frais, TVA
     */
    private static function partage(float $reste, float $taux): array
    {
        $reste = round(max(0, $reste), 2);
        if ($taux <= 0) {
            return [$reste, 0.0];
        }
        $tva = round($reste * $taux / (100 + $taux));
        // L'arrondi au franc de la TVA peut donner un franc de plus ou de moins
        foreach ([$tva, $tva + 1, $tva - 1] as $t) {
            if ($t >= 0 && abs(Tva::sur($reste - $t, $taux) - $t) < 0.01) {
                return [round($reste - $t, 2), $t];
            }
        }

        return [round($reste - $tva, 2), $tva];
    }
}
