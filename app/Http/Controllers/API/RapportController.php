<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\VentesDuMois;
use App\Support\ValeursExcel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Rapports pour les responsables. */
class RapportController extends Controller
{
    private const TITRES = ['Date', 'N° opération', 'Type', 'Client payeur', 'Contacts', 'Passager ou bénéficiaire', 'Autres voyageurs', 'Itinéraire ou prestation', 'Référence billet (PNR)',
        "Prix d'achat", "Frais de l'agence", 'Prix de vente', 'Espèces', 'Chèque', 'Wave / Orange Money', 'Virement ou carte', 'Avoir', 'Reste dû', 'Remarque'];

    /**
     * GET /rapports/chiffre-affaires?annee=2026 : le chiffre d'affaires mois par mois de l'année,
     * et année par année depuis la première vente. Mêmes définitions que le tableau de bord :
     *  - chiffre : prix de vente des ventes enregistrées (réservations confirmées, visas, voyages) ;
     *  - marge   : frais de l'agence, quand ils sont connus (sans_marge : ventes sans ce détail) ;
     *  - encaisse : paiements reçus dans le mois, quelle que soit la date de la vente.
     * Responsables seulement (la marge est interne).
     */
    public function chiffreAffaires(Request $request)
    {
        $request->validate(['annee' => ['nullable', 'integer', 'min:2000', 'max:2100']], ['annee.*' => 'Année non valable.']);
        $today = Carbon::today();

        // Première année d'activité : première vente ou premier paiement
        $premieres = array_filter([
            \App\Models\Reservation::query()->min('created_at'),
            \App\Models\DemandeVisa::query()->min('created_at'),
            \App\Models\Inscription::query()->min('created_at'),
            \App\Models\Paiement::query()->where('statut', 'recu')->min('date_paiement'),
        ]);
        $premierAn = $premieres ? min(array_map(fn ($d) => (int) Carbon::parse($d)->year, $premieres)) : $today->year;
        $premierAn = min($premierAn, $today->year);
        $annee = (int) ($request->input('annee') ?: $today->year);
        $depuis = Carbon::create(min($premierAn, $annee), 1, 1);
        $jusqua = Carbon::create(max($today->year, $annee), 12, 31);

        $ventes = VentesDuMois::totauxParMois($depuis, $jusqua);
        $encaisse = \App\Models\Paiement::query()->where('statut', 'recu')
            ->whereBetween('date_paiement', [$depuis->toDateString(), $jusqua->toDateString()])
            ->selectRaw("DATE_FORMAT(date_paiement, '%Y-%m') as mois, COALESCE(SUM(montant), 0) as m")
            ->groupBy('mois')->pluck('m', 'mois');

        $vide = ['ventes' => 0, 'chiffre' => 0.0, 'marge' => 0.0, 'sans_marge' => 0, 'encaisse' => 0.0];
        $chiffresDu = fn (string $m) => array_merge($vide, $ventes[$m] ?? [], ['encaisse' => (float) ($encaisse[$m] ?? 0)]);
        $additionner = function (array $lignes) use ($vide) {
            $t = $vide;
            foreach ($lignes as $l) {
                foreach (array_keys($vide) as $k) {
                    $t[$k] += $l[$k];
                }
            }

            return $t;
        };
        $arrondir = fn (array $c) => ['ventes' => (int) $c['ventes'], 'chiffre' => round($c['chiffre'], 2), 'marge' => round($c['marge'], 2),
            'sans_marge' => (int) $c['sans_marge'], 'encaisse' => round($c['encaisse'], 2)];

        $mois = [];
        for ($i = 1; $i <= 12; $i++) {
            $m = sprintf('%04d-%02d', $annee, $i);
            $mois[] = ['mois' => $m, 'a_venir' => Carbon::create($annee, $i, 1)->gt($today)] + $chiffresDu($m);
        }

        $parAnnee = [];
        for ($a = $premierAn; $a <= $today->year; $a++) {
            $parAnnee[] = ['annee' => $a] + $arrondir($additionner(array_map(fn ($i) => $chiffresDu(sprintf('%04d-%02d', $a, $i)), range(1, 12))));
        }

        return response()->json([
            'annee'      => $annee,
            'annees'     => range($today->year, $premierAn),
            'mois'       => array_map(fn ($l) => ['mois' => $l['mois'], 'a_venir' => $l['a_venir']] + $arrondir($l), $mois),
            'total'      => $arrondir($additionner($mois)),
            'par_annee'  => $parAnnee,
        ]);
    }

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
        // Un nom de client saisi « =… » reste du texte : seules nos sommes sont des formules
        Cell::setValueBinder(new ValeursExcel());
        ActivityLog::record('export', "Export : état des ventes, {$moisTexte}");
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
            $sh->setCellValueExplicit("{$col}{$tot}", $i > $t ? "=SUM({$col}" . ($t + 1) . ":{$col}{$i})" : '0', $i > $t ? DataType::TYPE_FORMULA : DataType::TYPE_NUMERIC);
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
