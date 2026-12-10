<?php

namespace App\Exports;

use App\Models\Client;
use App\Support\ClientFilters;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Les clients affichés (même recherche, mêmes filtres), sans leur passeport. */
class ClientsExport implements FromQuery, WithHeadings, WithMapping, ShouldAutoSize
{
    public function __construct(private ?Request $request = null)
    {
    }

    public function query()
    {
        $q = Client::query()->select('clients.*')->selectRaw(ClientFilters::sqlReste() . ' as reste')->selectRaw(ClientFilters::sqlDepart() . ' as depart_le');
        ClientFilters::search($q, (string) $this->request?->get('search'));
        ClientFilters::filtrer($q, $this->request?->get('filtre'));

        return ClientFilters::trier($q, 'alpha');
    }

    public function headings(): array
    {
        return ['Nom', 'Prénom', 'Téléphone', 'Email', 'Adresse', 'Pays', 'Reste à payer', 'Prochain départ'];
    }

    public function map($c): array
    {
        // Une cellule qui commence par = + - @ serait lue comme une formule par Excel
        $t = fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) && ! preg_match('/^\+?[\d\s().-]+$/', $v) ? "'" . $v : $v;

        return [$t($c->nom), $t($c->prenom), $c->telephone ? ' ' . $c->telephone : null, $t($c->email), $t($c->adresse), $t($c->pays), round((float) $c->reste), $c->depart_le];
    }
}
