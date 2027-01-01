<?php

namespace App\Support;

use App\Models\Agency;
use App\Services\CompteResultat;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/** Le compte de résultat dans Excel. Les totaux sont des formules : le fichier reste juste si on le retouche. */
final class CompteResultatExcel
{
    /**
     * @param array<int, string> $titres en-tête de chaque colonne de chiffres
     * @param array<int, array> $colonnes chiffres de chaque colonne
     * @param array<int, string> $notes
     */
    public static function classeur(?Agency $agence, string $titre, array $titres, array $colonnes, bool $avecTotal, array $notes): Spreadsheet
    {
        $c = new Spreadsheet();
        $sh = $c->getActiveSheet()->setTitle('Compte de résultat');
        Cell::setValueBinder(new ValeursExcel());
        $c->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sh->setCellValue('A1', $agence?->name ?? 'Agence');
        $sh->setCellValue('A2', $titre);
        $sh->setCellValue('A3', 'Montants en ' . ($agence?->currency ?: 'XOF'));
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sh->getStyle('A2')->getFont()->setBold(true)->setSize(12);

        $nb = count($colonnes);
        $fin = $nb + 1 + ($avecTotal ? 1 : 0);
        $lettre = fn (int $k) => Coordinate::stringFromColumnIndex($k);
        $der = $lettre($fin);
        $t = 5;
        $sh->fromArray(['', ...$titres, ...($avecTotal ? ['Total'] : [])], null, "A{$t}");
        $entete = $sh->getStyle("A{$t}:{$der}{$t}");
        $entete->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $entete->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('052468');
        $entete->getAlignment()->setHorizontal('right')->setVertical('center');
        $sh->getRowDimension($t)->setRowHeight(22);

        $i = $t;
        $debut = $i + 1;
        $rang = [];
        foreach (CompteResultat::lignes($colonnes) as $l) {
            $i++;
            $sh->setCellValue("A{$i}", $l['label']);
            $rang[$l['cle']] = $i;
            if ($l['genre'] === 'section') {
                $sh->getStyle("A{$i}")->getFont()->setBold(true)->getColor()->setRGB('052468');
                $debut = $i + 1;
                continue;
            }
            for ($k = 2; $k <= $fin; $k++) {
                $col = $lettre($k);
                $formule = match (true) {
                    $l['genre'] === 'total' => $i > $debut ? "=SUM({$col}{$debut}:{$col}" . ($i - 1) . ')' : null,
                    $l['cle'] === 'marge' => "={$col}{$rang['total_ventes']}-{$col}{$rang['total_achats']}",
                    $l['cle'] === 'resultat' => "={$col}{$rang['marge']}-{$col}{$rang['total_charges']}",
                    $avecTotal && $k === $fin => "=SUM(B{$i}:" . $lettre($fin - 1) . "{$i})",
                    default => null,
                };
                $formule !== null
                    ? $sh->setCellValueExplicit("{$col}{$i}", $formule, DataType::TYPE_FORMULA)
                    : $sh->setCellValueExplicit("{$col}{$i}", $l['valeurs'][$k - 2] ?? 0, DataType::TYPE_NUMERIC);
            }
            if ($l['genre'] !== 'ligne') {
                $style = $sh->getStyle("A{$i}:{$der}{$i}");
                $style->getFont()->setBold(true);
                $style->getBorders()->getTop()->setBorderStyle('thin');
                if ($l['genre'] === 'resultat') {
                    $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E9EEFB');
                }
            }
        }
        $sh->getStyle('B' . ($t + 1) . ":{$der}{$i}")->getNumberFormat()->setFormatCode('#,##0;-#,##0;-');
        $i++;
        foreach ($notes as $n) {
            $i++;
            $sh->setCellValue("A{$i}", $n);
            $sh->getStyle("A{$i}")->getFont()->setItalic(false)->setSize(9)->getColor()->setRGB('4B5563');
        }

        $sh->getColumnDimension('A')->setWidth(46);
        for ($k = 2; $k <= $fin; $k++) {
            $sh->getColumnDimensionByColumn($k)->setWidth($nb > 2 ? 14 : 20);
        }
        $sh->freezePane('B' . ($t + 1));
        $sh->getPageSetup()->setPaperSize(9)->setOrientation($nb > 2 ? 'landscape' : 'portrait')->setFitToWidth(1)->setFitToHeight(0);

        return $c;
    }
}
