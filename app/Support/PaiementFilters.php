<?php

namespace App\Support;

use App\Models\Facture;
use App\Models\Paiement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class PaiementFilters
{
    /** Recherche, facture, client et période : communs à la liste, ses totaux et son export. */
    public static function base(Request $r): Builder
    {
        $q = Paiement::query();
        $q->creePar($r->integer('cree_par') ?: null);
        $r->filled('facture_id') && $q->where('facture_id', (int) $r->get('facture_id'));
        $r->filled('client_id') && $q->whereIn('facture_id', FactureFilters::client(Facture::query(), (int) $r->get('client_id'))->select('factures.id'));
        $r->filled('date_from') && $q->whereDate('date_paiement', '>=', $r->get('date_from'));
        $r->filled('date_to') && $q->whereDate('date_paiement', '<=', $r->get('date_to'));
        if ($r->filled('search')) {
            $like = '%' . addcslashes(trim($r->get('search')), '%_\\') . '%';
            $q->where(fn ($w) => $w->where('reference', 'like', $like)
                ->orWhereIn('facture_id', FactureFilters::rechercher(Facture::query(), $r->get('search'))->select('factures.id')));
        }

        return $q;
    }

    /**
     * Un paiement réparti sur les achats d'un dossier n'apparaît qu'une fois dans une liste :
     * par sa première part (son montant entier est rendu par FactureDossier).
     */
    public static function tetes(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereNull('paiements.lot')
            ->orWhereRaw('paiements.id = (select min(p2.id) from paiements p2 where p2.lot = paiements.lot)'));
    }

    public static function etat(Builder $q, ?string $etat): Builder
    {
        return match ($etat) {
            'recu'       => $q->where('paiements.statut', 'recu')->where('montant', '>=', 0),
            'rendu'      => $q->where('paiements.statut', 'recu')->where('montant', '<', 0),
            'en_attente' => $q->where('paiements.statut', 'en_attente'),
            'annule'     => $q->whereIn('paiements.statut', ['annule', 'echoue']),
            default      => $q,
        };
    }
}
