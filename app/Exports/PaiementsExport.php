<?php

namespace App\Exports;

use App\Observers\PaiementObserver;
use App\Services\SuiviClient;
use App\Support\PaiementFilters;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Les paiements affichés (même recherche, mêmes filtres) : de quoi faire la caisse. */
class PaiementsExport implements FromQuery, WithHeadings, WithMapping, ShouldAutoSize
{
    private const ETATS = ['recu' => 'Reçu', 'en_attente' => 'En attente', 'annule' => 'Annulé', 'echoue' => 'Échoué'];

    public function __construct(private Request $request)
    {
    }

    public function query()
    {
        $q = PaiementFilters::etat(PaiementFilters::base($this->request), $this->request->get('statut'))
            ->with(['facture.reservation.client', 'facture.demandeVisa.client', 'facture.inscription.client', 'facture.inscription.depart.voyage', 'user:id,nom,prenom']);
        $this->request->filled('mode_paiement') && $q->where('mode_paiement', $this->request->get('mode_paiement'));

        return $q->orderByDesc('date_paiement')->orderByDesc('id');
    }

    public function headings(): array
    {
        return ['Date', 'Client', 'Facture', 'Dossier', 'Montant', 'Mode', 'Référence', 'État', 'Encaissé par', 'Notes'];
    }

    public function map($p): array
    {
        [$client, , $objet] = $p->facture ? PaiementObserver::contexte($p->facture) : [null, null, null];

        return array_map([FacturesExport::class, 'texte'], [$p->date_paiement?->format('d/m/Y'), $client, $p->facture?->numero, $objet, round((float) $p->montant, 2),
            SuiviClient::mode((string) $p->mode_paiement), $p->reference, (float) $p->montant < 0 ? 'Rendu au client' : (self::ETATS[$p->statut] ?? $p->statut),
            $p->user ? trim("{$p->user->prenom} {$p->user->nom}") : null, $p->motif_annulation ?: $p->notes]);
    }
}
