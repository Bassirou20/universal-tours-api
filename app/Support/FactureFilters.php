<?php

namespace App\Support;

use App\Models\Facture;
use Illuminate\Database\Eloquent\Builder;

/**
 * La seule définition de « payé » et de « reste à payer » : ce qui est facturé (ni brouillon,
 * ni annulé) moins ce qui a été reçu. Tableau de bord, listes, fiches et relances l'utilisent.
 *
 * Facture d'un dossier : elle compte les paiements de ses lignes (les factures des achats,
 * regroupées dessous). Ces lignes ne sont montrées nulle part à part : `visibles()` les écarte
 * des listes et des totaux, pour ne jamais compter deux fois le même argent.
 */
class FactureFilters
{
    public const SQL_PAYE = "((select coalesce(sum(p.montant), 0) from paiements p where p.facture_id = factures.id and p.statut = 'recu')
        + (case when factures.nature = 'groupe' then (select coalesce(sum(p.montant), 0) from paiements p inner join factures l on l.id = p.facture_id
            where l.groupe_id = factures.id and p.statut = 'recu') else 0 end))";
    public const SQL_RESTE = "greatest(0, factures.montant_total - " . self::SQL_PAYE . ")";
    public const INACTIVES = ['annule', 'brouillon'];
    public const ETATS = ['a_regler', 'impayee', 'partielle', 'a_relancer', 'payee', 'annulee', 'brouillon'];
    public const JOURS_RELANCE = 7;

    private const SQL_CLIENT = "coalesce((select r.client_id from reservations r where r.id = factures.reservation_id),
        (select v.client_id from demandes_visa v where v.id = factures.demande_visa_id),
        (select i.client_id from inscriptions i where i.id = factures.inscription_id),
        (select d.client_id from dossiers d where d.id = factures.dossier_id))";
    private const SQL_TEL = "replace(replace(replace(replace(coalesce(c.telephone,''), ' ', ''), '-', ''), '.', ''), '+', '')";

    /** Reste dû par lien : à placer dans une requête sur la table du dossier. */
    public static function sqlResteDe(string $cle, string $surId): string
    {
        return "(select coalesce(sum(greatest(0, f.montant_total - (select coalesce(sum(p.montant), 0) from paiements p where p.facture_id = f.id and p.statut = 'recu'))), 0)
            from factures f where f.{$cle} = {$surId} and f.statut not in ('annule', 'brouillon'))";
    }

    public static function client(Builder $q, int $clientId): Builder
    {
        return $q->whereRaw(self::SQL_CLIENT . ' = ?', [$clientId]);
    }

    /** Les factures que l'on montre et additionne : pas les lignes d'une facture de dossier. */
    public static function visibles(Builder $q): Builder
    {
        return $q->whereNull('factures.groupe_id');
    }

    public static function dues(Builder $q): Builder
    {
        return self::visibles($q)->whereNotIn('factures.statut', self::INACTIVES)->whereRaw(self::SQL_RESTE . ' > 0.5');
    }

    public static function etat(Builder $q, ?string $etat): Builder
    {
        return match ($etat) {
            'a_regler'   => self::dues($q),
            'impayee'    => self::dues($q)->whereRaw(self::SQL_PAYE . ' <= 0.5'),
            'partielle'  => self::dues($q)->whereRaw(self::SQL_PAYE . ' > 0.5'),
            // Échéance dépassée, ou émise depuis plus d'une semaine si aucune échéance
            'a_relancer' => self::dues($q)->whereRaw('coalesce(factures.due_date, date_add(factures.date_facture, interval ' . self::JOURS_RELANCE . ' day)) < curdate()'),
            'payee'      => $q->whereNotIn('factures.statut', self::INACTIVES)->whereRaw(self::SQL_RESTE . ' <= 0.5'),
            'annulee'    => $q->where('factures.statut', 'annule'),
            'brouillon'  => $q->where('factures.statut', 'brouillon'),
            default      => $q,
        };
    }

    /** État affiché d'une facture, calculé sur son argent. */
    public static function etatDe(Facture $f, float $paye): string
    {
        return match (true) {
            $f->statut === 'annule'                            => 'annulee',
            $f->statut === 'brouillon'                         => 'brouillon',
            (float) $f->montant_total - $paye <= 0.5           => 'payee',
            $paye > 0.5                                        => 'partielle',
            default                                            => 'impayee',
        };
    }

    /** Chaque mot doit se retrouver : numéro, dossier, nom, prénom, email ou téléphone du client. */
    public static function rechercher(Builder $q, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $q;
        }
        $chiffres = preg_replace('/\D/', '', $term);
        if (preg_match('/^[\d\s+().-]+$/', $term) && strlen($chiffres) >= 6) {
            return $q->where(fn ($w) => $w->where('factures.numero', 'like', "%{$chiffres}%")
                ->orWhereRaw('exists (select 1 from clients c where c.id = ' . self::SQL_CLIENT . ' and ' . self::SQL_TEL . ' like ?)', ['%' . substr($chiffres, -9) . '%']));
        }
        foreach (array_slice(preg_split('/\s+/', $term, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $achat = fn ($w) => $w
                ->orWhereHas('reservation', fn ($r) => $r->withTrashed()->where('reference', 'like', $like))
                ->orWhereHas('demandeVisa', fn ($r) => $r->withTrashed()->where('reference', 'like', $like))
                ->orWhereHas('inscription', fn ($r) => $r->where('reference', 'like', $like));
            $q->where(fn ($w) => $achat($w->where('factures.numero', 'like', $like))
                // Facture d'un dossier : sa référence et celles de ses achats ; ligne : le numéro de sa facture de dossier
                ->orWhereHas('dossier', fn ($d) => $d->where('reference', 'like', $like)->orWhere('titre', 'like', $like))
                ->orWhereHas('lignes', fn ($l) => $achat($l->whereRaw('0 = 1')))
                ->orWhereHas('groupe', fn ($g) => $g->where('numero', 'like', $like))
                ->orWhereRaw("exists (select 1 from clients c where c.id = " . self::SQL_CLIENT . " and concat_ws(' ', c.prenom, c.nom, c.email, c.telephone) like ?)", [$like]));
        }

        return $q;
    }

    /** Recherche, client, réservation et dates : les filtres communs à la liste, ses totaux et son export. */
    public static function base(\Illuminate\Http\Request $r): Builder
    {
        $q = self::visibles(self::rechercher(Facture::query(), $r->get('search')));
        $r->filled('client_id') && self::client($q, (int) $r->get('client_id'));
        $r->filled('reservation_id') && $q->where('reservation_id', (int) $r->get('reservation_id'));
        $q->creePar($r->integer('cree_par') ?: null);
        $r->filled('date_from') && $q->whereDate('date_facture', '>=', $r->get('date_from'));
        $r->filled('date_to') && $q->whereDate('date_facture', '<=', $r->get('date_to'));

        return $q;
    }

    /** L'état demandé, anciens noms compris. */
    public static function etatDemande(\Illuminate\Http\Request $r): ?string
    {
        if ($r->filled('etat')) {
            return in_array($r->get('etat'), self::ETATS, true) ? $r->get('etat') : null;
        }
        if ($r->boolean('follow')) {
            return 'a_regler';
        }

        return match ($r->get('statut')) {
            'payee', 'paye_totalement' => 'payee', 'partielle', 'paye_partiellement' => 'partielle',
            'impayee', 'emis' => 'impayee', 'annule', 'annulee' => 'annulee', 'brouillon' => 'brouillon', default => null,
        };
    }

    public static function trier(Builder $q, ?string $tri): Builder
    {
        return match ($tri) {
            'reste'  => $q->orderByRaw(self::SQL_RESTE . ' desc')->orderByDesc('factures.id'),
            'ancien' => $q->orderBy('factures.date_facture')->orderBy('factures.id'),
            default  => $q->orderByDesc('factures.date_facture')->orderByDesc('factures.id'),
        };
    }
}
