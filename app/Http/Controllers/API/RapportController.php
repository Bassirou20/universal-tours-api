<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\VentesDuMois;
use Carbon\Carbon;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Rapports pour les responsables. */
class RapportController extends Controller
{
    private const TITRES = ['Date', 'N° opération', 'Type', 'Client payeur', 'Contacts', 'Passager ou bénéficiaire', 'Autres voyageurs', 'Itinéraire ou prestation', 'Référence billet (PNR)',
        "Prix d'achat", "Frais de l'agence", 'Prix de vente', 'Espèces', 'Chèque', 'Wave / Orange Money', 'Virement ou carte', 'Avoir', 'Reste dû', 'Remarque'];

    /**
     * GET /rapports/etat-ventes?mois=2026-03 : l'état des ventes du mois, au format de
     * l'état tenu jusqu'ici dans Excel. Les colonnes de paiement viennent des encaissements
     * enregistrés ; le prix d'achat et les frais restent internes à l'agence.
     */
    public function etatVentes(Request $request)
    {
        $request->validate(['mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']], ['mois.regex' => 'Mois au format AAAA-MM.']);
        $debut = Carbon::createFromFormat('Y-m-d', ($request->mois ?: now()->format('Y-m')) . '-01')->startOfDay();
        $fin = $debut->copy()->endOfMonth();
        $lignes = VentesDuMois::lignes($debut, $fin);
        // Colonne TVA seulement si une vente du mois en porte (agence qui applique la TVA)
        $avecTva = $lignes->contains(fn ($l) => $l['tva'] > 0);
        $titres = $avecTva ? array_merge(array_slice(self::TITRES, 0, 11), ['TVA'], array_slice(self::TITRES, 11)) : self::TITRES;
        $agence = current_agency();
        $moisTexte = mb_convert_case($debut->locale('fr')->translatedFormat('F Y'), MB_CASE_TITLE);

        $c = new Spreadsheet();
        $sh = $c->getActiveSheet()->setTitle(mb_substr($moisTexte, 0, 31));
        $der = Coordinate::stringFromColumnIndex(count($titres));
        $sh->setCellValue('A1', $agence?->name ?? 'Agence');
        $sh->setCellValue('A2', trim(implode(', ', array_filter([$agence?->address, $agence?->phone ? 'Tél : ' . $agence->phone : null]))));
        $sh->setCellValue('A4', 'ÉTAT DES VENTES : ' . mb_strtoupper($moisTexte));
        $sh->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sh->getStyle('A4')->getFont()->setBold(true)->setSize(12);

        $t = 6; // ligne des titres
        $sh->fromArray($titres, null, "A{$t}");
        $sh->getStyle("A{$t}:{$der}{$t}")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sh->getStyle("A{$t}:{$der}{$t}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('052468');
        $sh->getStyle("A{$t}:{$der}{$t}")->getAlignment()->setWrapText(true)->setVertical('center');

        $i = $t;
        foreach ($lignes as $l) {
            $i++;
            $sh->fromArray([
                Carbon::parse($l['date'])->format('d/m/Y'), $l['numero'], $l['type'], $l['client'], $l['contact'], $l['voyageur'], $l['autres_voyageurs'], $l['libelle'], $l['pnr'],
                ...($avecTva ? [$l['achat'], $l['frais'], $l['tva'] ?: null, $l['total']] : [$l['achat'], $l['frais'], $l['total']]),
                $l['recu']['especes'] ?: null, $l['recu']['cheque'] ?: null, $l['recu']['mobile'] ?: null, $l['recu']['virement_carte'] ?: null, $l['recu']['avoir'] ?: null,
                $l['reste'], $l['remarque'],
            ], null, "A{$i}", true);
        }
        // Totaux : formules, pour que le fichier reste juste si on le retouche
        $tot = $i + 1;
        $sh->setCellValue("A{$tot}", 'TOTAL');
        $finSommes = $avecTva ? 19 : 18;
        foreach (range(10, $finSommes) as $k) {
            $col = Coordinate::stringFromColumnIndex($k);
            $sh->setCellValue("{$col}{$tot}", $i > $t ? "=SUM({$col}" . ($t + 1) . ":{$col}{$i})" : 0);
        }
        $sh->getStyle("A{$tot}:{$der}{$tot}")->getFont()->setBold(true);
        $sh->getStyle("A{$tot}:{$der}{$tot}")->getBorders()->getTop()->setBorderStyle('thin');
        $sh->getStyle('J' . ($t + 1) . ':' . Coordinate::stringFromColumnIndex($finSommes) . $tot)->getNumberFormat()->setFormatCode('#,##0');

        $largeurs = [12, 16, 14, 24, 16, 24, 24, 26, 14, 14, 14, 14, 13, 13, 15, 15, 13, 13, 22];
        if ($avecTva) {
            array_splice($largeurs, 11, 0, [12]);
        }
        foreach ($largeurs as $k => $w) {
            $sh->getColumnDimensionByColumn($k + 1)->setWidth($w);
        }
        $sh->getRowDimension($t)->setRowHeight(32);
        $sh->freezePane('A' . ($t + 1));
        $sh->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);

        $nomFichier = 'etat-des-ventes-' . $debut->format('Y-m') . '.xlsx';

        return response()->streamDownload(fn () => (new Xlsx($c))->save('php://output'), $nomFichier, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
