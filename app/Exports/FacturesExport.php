<?php

namespace App\Exports;

use App\Observers\PaiementObserver;
use App\Support\FactureFilters;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Les factures affichées (même recherche, mêmes filtres). */
class FacturesExport implements FromQuery, WithHeadings, WithMapping, ShouldAutoSize
{
    private const ETATS = ['payee' => 'Payée', 'partielle' => 'Partielle', 'impayee' => 'Impayée', 'annulee' => 'Annulée', 'brouillon' => 'Brouillon'];

    public function __construct(private Request $request)
    {
    }

    public function query()
    {
        $q = FactureFilters::base($this->request)->select('factures.*')->selectRaw(FactureFilters::SQL_PAYE . ' as paye_calc')
            ->with(['reservation.client', 'demandeVisa.client', 'inscription.client', 'inscription.depart.voyage']);

        return FactureFilters::trier(FactureFilters::etat($q, FactureFilters::etatDemande($this->request)), $this->request->get('tri'));
    }

    public function headings(): array
    {
        return ['Numéro', 'Date', 'Échéance', 'Client', 'Dossier', 'Montant', 'Payé', 'Reste', 'État'];
    }

    public function map($f): array
    {
        [$client, , $objet] = PaiementObserver::contexte($f);
        $paye = (float) $f->paye_calc;
        $inactive = in_array($f->statut, FactureFilters::INACTIVES, true);

        return array_map([self::class, 'texte'], [$f->numero, $f->date_facture?->format('d/m/Y'), $f->due_date ? \Carbon\Carbon::parse($f->due_date)->format('d/m/Y') : null, $client, $objet,
            round((float) $f->montant_total), round($paye), $inactive ? 0 : round(max(0, (float) $f->montant_total - $paye)), self::ETATS[FactureFilters::etatDe($f, $paye)]]);
    }

    /** Une cellule qui commence par = + - @ serait lue comme une formule par Excel. */
    public static function texte($v)
    {
        return is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;
    }
}
