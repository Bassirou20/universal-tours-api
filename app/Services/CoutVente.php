<?php

namespace App\Services;

use App\Models\DemandeVisa;
use App\Models\Depense;
use App\Models\Reservation;

/**
 * Ce qu'une vente a coûté à l'agence, pour le compte de résultat :
 *  - son prix d'achat, quand il est connu ;
 *  - ou le billet, l'hôtel acheté ailleurs et relié à cette vente dans les dépenses. Les deux
 *    disent la même chose : le plus élevé compte, jamais les deux ;
 *  - plus les autres dépenses reliées (transport, frais divers).
 * Sans rien de tout cela, le coût est pris égal au prix de vente : aucun bénéfice n'est inventé.
 */
class CoutVente
{
    /** Dépenses qui sont l'achat lui-même. */
    public const ACHATS = ['billet_externe', 'hotel_externe', 'achat_billet', 'achat_assurance'];
    /** Dépenses tenues par l'application : l'achat est déjà dans la vente, la TVA est comptée à part. */
    public const AUTOMATIQUES = [ReservationDepenseService::SOURCE, TvaDepenseService::SOURCE];

    /** Dépenses reliées, par vente : « achats » et « extras ». */
    public static function reliees(string $colonne)
    {
        $achats = "'" . implode("','", self::ACHATS) . "'";

        return Depense::query()->whereNotNull($colonne)->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', self::AUTOMATIQUES))
            ->selectRaw("{$colonne}, SUM(CASE WHEN categorie IN ({$achats}) THEN montant ELSE 0 END) as achats, SUM(CASE WHEN categorie IN ({$achats}) THEN 0 ELSE montant END) as extras")
            ->groupBy($colonne);
    }

    /** Ventes sans aucune dépense reliée : une dépense reliée donne déjà leur coût. */
    public static function sansDepenseReliee($q, string $table, string $colonne)
    {
        return $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('depenses as dl')->whereColumn("dl.{$colonne}", "{$table}.id")
            ->where('dl.montant', '>', 0)->where(fn ($w) => $w->whereNull('dl.source')->orWhereNotIn('dl.source', self::AUTOMATIQUES)));
    }

    /** Coût en SQL ; $ht : prix hors TVA, $marge : frais de l'agence, $inconnu : condition « prix d'achat inconnu ». */
    public static function sql(string $ht, string $marge, string $inconnu): string
    {
        $a = 'COALESCE(dep.achats, 0)';
        $x = 'COALESCE(dep.extras, 0)';

        return "(CASE WHEN {$inconnu} THEN (CASE WHEN {$a} + {$x} > 0 THEN {$a} + {$x} ELSE {$ht} END) ELSE GREATEST(0, {$ht} - {$marge}, {$a}) + {$x} END)";
    }

    /** Même règle, pour une vente. */
    public static function de(?float $achatConnu, float $prixHt, float $achats, float $extras): float
    {
        return $achatConnu === null ? ($achats + $extras > 0 ? $achats + $extras : $prixHt) : max(0, $achatConnu, $achats) + $extras;
    }

    /** Enregistrer (ou supprimer) cette dépense changerait-il le coût de la vente ? */
    public static function changeAvec(Reservation|DemandeVisa $v, Depense $d, bool $supprimee): bool
    {
        $colonne = $v instanceof Reservation ? 'reservation_id' : 'demande_visa_id';
        $ht = (float) $v->montant_total - (float) $v->montant_tva;
        $connu = $v instanceof Reservation
            ? (PrixAchat::inconnu($v) ? null : $ht - (float) $v->montant_taxes)
            : (PrixAchat::visaInconnu($v) ? null : $ht - (float) $v->frais_service * max(1, $v->demandeurs()->count()));
        $lignes = Depense::withoutGlobalScopes()->where($colonne, $v->id)->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', self::AUTOMATIQUES))
            ->get(['id', 'categorie', 'montant']);
        $cout = function ($lignes) use ($connu, $ht) {
            [$a, $x] = $lignes->partition(fn ($l) => in_array($l->categorie, self::ACHATS, true));

            return self::de($connu, $ht, (float) $a->sum(fn ($l) => (float) $l->montant), (float) $x->sum(fn ($l) => (float) $l->montant));
        };
        $apres = $lignes->where('id', '!=', $d->id)->values();
        if (! $supprimee && (int) $d->{$colonne} === (int) $v->id) {
            $apres = $apres->push($d);
        }

        return abs($cout($lignes) - $cout($apres)) >= 0.5;
    }
}
