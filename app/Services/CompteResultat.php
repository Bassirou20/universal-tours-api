<?php

namespace App\Services;

use App\Models\DemandeVisa;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Compte de résultat de l'agence, mois par mois : ventes, achats, marge, charges, résultat.
 *
 *  - ventes  : les mêmes que le chiffre d'affaires (VentesDuMois), au mois où elles sont
 *              enregistrées, plus les pénalités facturées, moins la TVA à reverser ;
 *  - achats  : le coût de chaque vente (CoutVente), au mois de la vente, les dépenses des départs
 *              de voyage et les billets ou hôtels achetés ailleurs sans vente reliée, à leur date ;
 *  - charges : toutes les autres dépenses, payées ou à régler, par catégorie, à leur date.
 *
 * Il ne comprend que ce qui est enregistré dans l'application.
 */
class CompteResultat
{
    public const VENTES = ['billet_avion' => "Billets d'avion", 'hotel' => 'Hôtels', 'voiture' => 'Voitures', 'assurance' => 'Assurances',
        'visa' => 'Visas', 'voyage' => 'Voyages', 'autre' => 'Autres ventes', 'penalites' => 'Pénalités facturées', 'tva' => "TVA à reverser à l'État"];
    public const ACHATS = ['billet_avion' => "Billets d'avion", 'hotel' => 'Hôtels', 'voiture' => 'Voitures', 'assurance' => 'Assurances',
        'visa' => 'Visas', 'voyage' => 'Voyages (dépenses des départs)', 'autre' => 'Autres ventes', 'sans_vente' => 'Billets et hôtels achetés ailleurs, sans vente reliée'];
    public const CHARGES = ['salaires' => 'Salaires', 'bureau' => 'Bureau', 'transport' => 'Transport', 'marketing' => 'Publicité', 'autre' => 'Autres charges'];
    private const TYPES = ['billet_avion', 'hotel', 'voiture', 'assurance'];

    /** Premier mois où l'agence a une vente ou une dépense. */
    public static function premierMois(): ?string
    {
        $dates = array_filter([Reservation::query()->min('created_at'), DemandeVisa::query()->min('created_at'), Inscription::query()->min('created_at'), Depense::query()->min('date_depense')]);

        return $dates ? min(array_map(fn ($d) => Carbon::parse($d)->format('Y-m'), $dates)) : null;
    }

    /** @return array<string, array> chiffres de chaque mois de l'année, par AAAA-MM */
    public static function parMois(int $annee): array
    {
        $entre = [Carbon::create($annee, 1, 1)->startOfDay(), Carbon::create($annee, 12, 31)->endOfDay()];
        $dates = [$entre[0]->toDateString(), $entre[1]->toDateString()];
        $mois = [];
        for ($i = 1; $i <= 12; $i++) {
            $mois[sprintf('%04d-%02d', $annee, $i)] = self::vide();
        }
        $ajouter = function (string $m, string $groupe, string $cle, float $montant) use (&$mois) {
            $mois[$m][$groupe][$cle] = ($mois[$m][$groupe][$cle] ?? 0.0) + $montant;
        };
        $vente = function (object $l, string $cle) use (&$mois, $ajouter) {
            $ajouter($l->mois, 'ventes', $cle, (float) $l->chiffre);
            $ajouter($l->mois, 'ventes', 'tva', -(float) $l->tva);
            $ajouter($l->mois, 'achats', $cle, (float) $l->cout);
            $mois[$l->mois]['nombre'] += (int) $l->n;
            $mois[$l->mois]['sans_prix_achat'] += (int) $l->sans_prix;
            $mois[$l->mois]['montant_sans_prix'] += (float) $l->montant_sans_prix;
        };
        $sansPrix = fn (string $inconnu, string $table) => "({$inconnu} AND COALESCE(dep.achats, 0) + COALESCE(dep.extras, 0) <= 0 AND {$table}.montant_total > 0)";

        // Réservations confirmées
        $ht = '(COALESCE(reservations.montant_total, 0) - COALESCE(reservations.montant_tva, 0))';
        $s = $sansPrix(PrixAchat::SQL_INCONNU, 'reservations');
        foreach (Reservation::query()->where('reservations.statut', Reservation::STATUT_CONFIRME)->whereBetween('reservations.created_at', $entre)
            ->leftJoinSub(CoutVente::reliees('reservation_id'), 'dep', 'dep.reservation_id', '=', 'reservations.id')
            ->selectRaw("DATE_FORMAT(reservations.created_at, '%Y-%m') as mois, reservations.type as type, COUNT(*) as n, COALESCE(SUM(reservations.montant_total), 0) as chiffre,"
                . ' COALESCE(SUM(reservations.montant_tva), 0) as tva, COALESCE(SUM(' . CoutVente::sql($ht, 'COALESCE(reservations.montant_taxes, 0)', PrixAchat::SQL_INCONNU) . '), 0) as cout,'
                . " COALESCE(SUM(CASE WHEN {$s} THEN 1 ELSE 0 END), 0) as sans_prix, COALESCE(SUM(CASE WHEN {$s} THEN reservations.montant_total ELSE 0 END), 0) as montant_sans_prix")
            ->groupBy('mois', 'reservations.type')->toBase()->get() as $l) {
            $vente($l, $l->type === Reservation::TYPE_EVISA ? 'visa' : (in_array($l->type, self::TYPES, true) ? $l->type : 'autre'));
        }

        // Demandes de visa : frais par demandeur
        $ht = '(COALESCE(demandes_visa.montant_total, 0) - COALESCE(demandes_visa.montant_tva, 0))';
        $marge = 'COALESCE(demandes_visa.frais_service, 0) * GREATEST(1, COALESCE(dvd.nb, 0))';
        $s = $sansPrix(PrixAchat::SQL_VISA_INCONNU, 'demandes_visa');
        foreach (DemandeVisa::query()->where('demandes_visa.statut', '!=', DemandeVisa::STATUT_ANNULE)->whereBetween('demandes_visa.created_at', $entre)
            ->leftJoinSub(DB::table('demandes_visa_demandeurs')->selectRaw('demande_visa_id, COUNT(*) as nb')->groupBy('demande_visa_id'), 'dvd', 'dvd.demande_visa_id', '=', 'demandes_visa.id')
            ->leftJoinSub(CoutVente::reliees('demande_visa_id'), 'dep', 'dep.demande_visa_id', '=', 'demandes_visa.id')
            ->selectRaw("DATE_FORMAT(demandes_visa.created_at, '%Y-%m') as mois, COUNT(*) as n, COALESCE(SUM(demandes_visa.montant_total), 0) as chiffre,"
                . ' COALESCE(SUM(demandes_visa.montant_tva), 0) as tva, COALESCE(SUM(' . CoutVente::sql($ht, $marge, PrixAchat::SQL_VISA_INCONNU) . '), 0) as cout,'
                . " COALESCE(SUM(CASE WHEN {$s} THEN 1 ELSE 0 END), 0) as sans_prix, COALESCE(SUM(CASE WHEN {$s} THEN demandes_visa.montant_total ELSE 0 END), 0) as montant_sans_prix")
            ->groupBy('mois')->toBase()->get() as $l) {
            $vente($l, 'visa');
        }

        // Inscriptions aux voyages ; annulées, il ne reste que leur pénalité
        foreach (Inscription::query()->whereBetween('created_at', $entre)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as mois, SUM(CASE WHEN statut = 'inscrit' THEN 1 ELSE 0 END) as n, COALESCE(SUM(CASE WHEN statut = 'inscrit' THEN montant_du ELSE 0 END), 0) as chiffre,"
                . " COALESCE(SUM(CASE WHEN statut = 'annulee' THEN penalite ELSE 0 END), 0) as penalites")
            ->groupBy('mois')->toBase()->get() as $l) {
            $ajouter($l->mois, 'ventes', 'voyage', (float) $l->chiffre);
            $ajouter($l->mois, 'ventes', 'penalites', (float) $l->penalites);
            $mois[$l->mois]['nombre'] += (int) $l->n;
        }
        foreach (Facture::query()->where('nature', Facture::PENALITE)->whereNotIn('statut', ['annule', 'brouillon'])->whereBetween('date_facture', $dates)
            ->selectRaw("DATE_FORMAT(date_facture, '%Y-%m') as mois, COALESCE(SUM(montant_total), 0) as m")->groupBy('mois')->toBase()->get() as $l) {
            $ajouter($l->mois, 'ventes', 'penalites', (float) $l->m);
        }

        // Dépenses qui ne sont pas déjà dans le coût d'une vente
        $achats = "'" . implode("','", CoutVente::ACHATS) . "'";
        foreach (Depense::query()->whereBetween('date_depense', $dates)
            ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', CoutVente::AUTOMATIQUES))->where('categorie', '!=', TvaDepenseService::CATEGORIE)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('reservations as r')->whereColumn('r.id', 'depenses.reservation_id')->where('r.statut', Reservation::STATUT_CONFIRME)->whereNull('r.deleted_at'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('demandes_visa as v')->whereColumn('v.id', 'depenses.demande_visa_id')->where('v.statut', '!=', DemandeVisa::STATUT_ANNULE)->whereNull('v.deleted_at'))
            ->selectRaw("DATE_FORMAT(date_depense, '%Y-%m') as mois, CASE WHEN depart_id IS NOT NULL THEN 'voyage' WHEN categorie IN ({$achats}) THEN 'sans_vente' ELSE '' END as achat,"
                . " CASE WHEN depart_id IS NOT NULL OR categorie IN ({$achats}) THEN '' ELSE categorie END as charge, COUNT(*) as n, COALESCE(SUM(montant), 0) as m")
            ->groupBy('mois', 'achat', 'charge')->toBase()->get() as $l) {
            if ($l->achat !== '') {
                $ajouter($l->mois, 'achats', $l->achat, (float) $l->m);
                $mois[$l->mois]['achats_sans_vente'] += $l->achat === 'sans_vente' ? (int) $l->n : 0;
            } else {
                $ajouter($l->mois, 'charges', isset(self::CHARGES[$l->charge]) ? $l->charge : 'autre', (float) $l->m);
            }
        }

        return array_map(self::totaliser(...), $mois);
    }

    /** Somme de plusieurs mois. */
    public static function additionner(array $mois): array
    {
        $t = self::vide();
        foreach ($mois as $c) {
            foreach (['ventes', 'achats', 'charges'] as $g) {
                foreach ($c[$g] as $k => $v) {
                    $t[$g][$k] = ($t[$g][$k] ?? 0.0) + $v;
                }
            }
            foreach (['nombre', 'sans_prix_achat', 'montant_sans_prix', 'achats_sans_vente'] as $k) {
                $t[$k] += $c[$k];
            }
        }

        return self::totaliser($t);
    }

    /**
     * Les lignes du compte de résultat, prêtes à afficher : la page, l'Excel et le PDF montrent les
     * mêmes, dans le même ordre. Une ligne à zéro partout n'y est pas.
     *
     * @param array<int, array> $colonnes chiffres de chaque colonne (mois, année…)
     * @return array<int, array{genre: string, cle: string, label: string, valeurs: array<int, float>}>
     */
    public static function lignes(array $colonnes): array
    {
        $out = [];
        $section = function (string $groupe, array $labels, string $titre, string $total) use (&$out, $colonnes) {
            $out[] = ['genre' => 'section', 'cle' => $groupe, 'label' => $titre, 'valeurs' => []];
            foreach ($labels as $k => $label) {
                $v = array_map(fn ($c) => round($c[$groupe][$k] ?? 0.0, 2), $colonnes);
                if (array_filter($v, fn ($x) => abs($x) >= 0.5)) {
                    $out[] = ['genre' => 'ligne', 'cle' => "{$groupe}.{$k}", 'label' => $label, 'valeurs' => $v];
                }
            }
            $out[] = ['genre' => 'total', 'cle' => "total_{$groupe}", 'label' => $total, 'valeurs' => array_map(fn ($c) => round($c["total_{$groupe}"], 2), $colonnes)];
        };
        $avecTva = (bool) array_filter($colonnes, fn ($c) => abs($c['ventes']['tva'] ?? 0) >= 0.5);
        $section('ventes', self::VENTES, 'Ventes', $avecTva ? 'Total des ventes, sans la TVA' : 'Total des ventes');
        $section('achats', self::ACHATS, 'Achats', 'Total des achats');
        $out[] = ['genre' => 'resultat', 'cle' => 'marge', 'label' => 'Marge', 'valeurs' => array_map(fn ($c) => round($c['marge'], 2), $colonnes)];
        $section('charges', self::CHARGES, 'Charges', 'Total des charges');
        $out[] = ['genre' => 'resultat', 'cle' => 'resultat', 'label' => 'Résultat', 'valeurs' => array_map(fn ($c) => round($c['resultat'], 2), $colonnes)];

        return $out;
    }

    private static function vide(): array
    {
        return ['nombre' => 0, 'sans_prix_achat' => 0, 'montant_sans_prix' => 0.0, 'achats_sans_vente' => 0, 'ventes' => [], 'achats' => [], 'charges' => []];
    }

    private static function totaliser(array $c): array
    {
        foreach (['ventes', 'achats', 'charges'] as $g) {
            $c["total_{$g}"] = (float) array_sum($c[$g]);
        }
        $c['marge'] = $c['total_ventes'] - $c['total_achats'];
        $c['resultat'] = $c['marge'] - $c['total_charges'];

        return $c;
    }
}
