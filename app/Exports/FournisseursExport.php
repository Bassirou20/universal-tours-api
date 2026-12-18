<?php

namespace App\Exports;

use App\Models\Fournisseur;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Les fournisseurs affichés (même recherche, même type). Les premières colonnes sont celles
 * de l'import : le fichier exporté peut être complété puis réimporté.
 */
class FournisseursExport implements FromQuery, WithHeadings, WithMapping, WithTitle, ShouldAutoSize
{
    /** Colonnes communes à l'export, au modèle et à l'import. */
    public const COLONNES = ['Nom', 'Type', 'Téléphone', 'Email', 'Site web', 'Note'];

    public function __construct(private Builder $requete)
    {
    }

    public function query()
    {
        return $this->requete;
    }

    public function title(): string
    {
        return 'Fournisseurs';
    }

    public function headings(): array
    {
        return [...self::COLONNES, 'Achats', 'À régler'];
    }

    public function map($f): array
    {
        // Une cellule qui commence par = + - @ serait lue comme une formule par Excel
        $t = fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v;

        return [$t($f->nom), Fournisseur::TYPES[$f->type] ?? null, $f->telephone ? ' ' . $f->telephone : null, $t($f->email), $t($f->site_web), $t($f->description),
            round((float) $f->total_achats), round((float) $f->a_regler)];
    }
}
