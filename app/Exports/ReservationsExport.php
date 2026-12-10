<?php

namespace App\Exports;

use App\Models\Reservation;
use App\Support\ReservationFilters;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Illuminate\Http\Request;
use Carbon\Carbon;

class ReservationsExport implements
    FromQuery,
    WithHeadings,
    WithMapping,
    WithColumnWidths,
    WithStyles
{
    public function __construct(private Request $request) {}

    public function query()
    {
        $query = Reservation::query()
            ->with([
                'client'           => fn($q) => $q->withTrashed(),
                'produit',
                'forfait',
                'flightDetails',
                'assuranceDetails',
                'evisaDetails',
                'hotelDetails',
                'carDetails',
                'factures.paiements',
            ])
            ->select('reservations.*')
            ->orderByDesc('reservations.created_at');

        // Mêmes filtres que la liste affichée (statut, impayées, recherche…)
        ReservationFilters::apply($query, $this->request);

        return $query;
    }

    public function headings(): array
    {
        return [
            'Référence',
            'Date',
            'Type',
            'Statut',
            'Client',
            'Téléphone',
            'Email',
            'Nb personnes',
            "Prix d'achat (FCFA)",
            "Frais de l'agence (FCFA)",
            'Prix de vente (FCFA)',
            'Payé (FCFA)',
            'Reste à payer (FCFA)',
            'Produit / Forfait',
            'Détails',
            'Notes',
        ];
    }

    public function map($r): array
    {
        $client = $r->client;
        $clientName = trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) ?: ($client->nom ?? '—');

        $typeLabels = [
            'billet_avion' => "Billet d'avion",
            'hotel'        => 'Hôtel',
            'voiture'      => 'Location voiture',
            'evenement'    => 'Événement',
            'forfait'      => 'Forfait',
            'assurance'    => 'Assurance',
            'evisa'        => 'E-Visa',
        ];
        $typeLabel = $typeLabels[$r->type] ?? ucfirst($r->type ?? '');

        $statutLabels = [
            'confirmee'  => 'Confirmée',
            'annulee'    => 'Annulée',
            'en_attente' => 'En attente',
            'brouillon'  => 'Brouillon',
        ];
        $statutLabel = $statutLabels[$r->statut] ?? ucfirst($r->statut ?? '');

        // Même règle que l'application : seules les factures émises comptent (ni annulées ni
        // en brouillon) ; l'argent reçu, remboursements déduits ; sans facture, rien n'est dû
        $factures  = ($r->factures ?? collect())->reject(fn ($f) => in_array($f->statut, \App\Support\FactureFilters::INACTIVES, true));
        $total     = (float) ($r->montant_total ?? 0);
        $totalPaid = (float) $factures->sum(fn ($f) => $f->paiements->where('statut', 'recu')->sum('montant'));
        $remaining = $factures->isEmpty() ? 0.0 : max(0, (float) $factures->sum('montant_total') - $totalPaid);

        // Produit / forfait
        $produitLabel = $r->produit?->nom ?? $r->forfait?->nom ?? '';

        // Détails spécifiques par type
        $details = '';
        if ($r->type === 'billet_avion' && $r->flightDetails) {
            $fd = $r->flightDetails;
            $parts = array_filter([
                $fd->ville_depart && $fd->ville_arrivee ? "{$fd->ville_depart} - {$fd->ville_arrivee}" : null,
                $fd->compagnie,
                $fd->pnr ? "PNR: {$fd->pnr}" : null,
            ]);
            $details = implode(', ', $parts);
        } elseif ($r->type === 'evisa' && $r->evisaDetails) {
            $ev = $r->evisaDetails;
            $details = implode(', ', array_filter([
                $ev->pays_destination,
                $ev->type_visa,
                $ev->date_voyage ? Carbon::parse($ev->date_voyage)->format('d/m/Y') : null,
            ]));
        } elseif ($r->type === 'hotel' && $r->hotelDetails) {
            $h = $r->hotelDetails;
            $details = implode(', ', array_filter([
                $h->etablissement,
                $h->date_arrivee ? Carbon::parse($h->date_arrivee)->format('d/m/Y') . ($h->date_depart ? ' au ' . Carbon::parse($h->date_depart)->format('d/m/Y') : '') : null,
                $h->nb_chambres ? $h->nb_chambres . ' chambre(s)' : null,
            ]));
        } elseif ($r->type === 'voiture' && $r->carDetails) {
            $c = $r->carDetails;
            $details = implode(', ', array_filter([
                $c->vehicule,
                $c->date_prise ? Carbon::parse($c->date_prise)->format('d/m/Y') . ($c->date_restitution ? ' au ' . Carbon::parse($c->date_restitution)->format('d/m/Y') : '') : null,
            ]));
        } elseif ($r->type === 'assurance' && $r->assuranceDetails) {
            $as = $r->assuranceDetails;
            $details = implode(', ', array_filter([
                $as->libelle,
                $as->date_debut ? Carbon::parse($as->date_debut)->format('d/m/Y') : null,
                $as->date_fin   ? 'au ' . Carbon::parse($as->date_fin)->format('d/m/Y') : null,
            ]));
        }

        return [
            $r->reference ?? '',
            $r->created_at ? Carbon::parse($r->created_at)->format('d/m/Y') : '',
            $typeLabel,
            $statutLabel,
            $clientName,
            $client->telephone ?? '',
            $client->email ?? '',
            $r->nombre_personnes ?? 1,
            (float) ($r->montant_sous_total ?? 0),
            (float) ($r->montant_taxes ?? 0),
            $total,
            $totalPaid,
            $remaining,
            $produitLabel,
            $details,
            $r->notes ?? '',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 16,  // Référence
            'B' => 12,  // Date
            'C' => 18,  // Type
            'D' => 14,  // Statut
            'E' => 24,  // Client
            'F' => 16,  // Téléphone
            'G' => 26,  // Email
            'H' => 12,  // Nb personnes
            'I' => 18,  // Prix d'achat
            'J' => 18,  // Frais de l'agence
            'K' => 18,  // Prix de vente
            'L' => 16,  // Payé
            'M' => 18,  // Reste à payer
            'N' => 22,  // Produit
            'O' => 36,  // Détails
            'P' => 30,  // Notes
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            // En-tête en gras, fond bleu foncé, texte blanc
            1 => [
                'font'      => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill'      => ['fillType' => 'solid', 'startColor' => ['argb' => 'FF0F3460']],
                'alignment' => ['vertical' => 'center', 'wrapText' => false],
            ],
        ];
    }
}
