<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\ImportVentes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Import de réservations depuis Excel : modèle à remplir, vérification sans rien écrire,
 * puis import. Relancer le même fichier ne crée aucun double.
 */
class ReservationImportController extends Controller
{
    /** GET /reservations/import/modele : le fichier à remplir. */
    public function modele()
    {
        $c = new Spreadsheet();
        $sh = $c->getActiveSheet()->setTitle('Réservations');
        $sh->fromArray(ImportVentes::MODELE, null, 'A1');
        $sh->fromArray([
            ['05/01/2026', 'Awa Diop', '77 123 45 67', 'Awa Diop', 'Billet', 'Dakar - Paris', 'ABC123', '20/01/2026', 350000, 25000, 375000, 100000],
            ['06/01/2026', 'Moussa Ndiaye', '78 000 00 00', 'Fatou Ndiaye', 'Assurance', 'Assurance voyage Schengen', '', '20/01/2026', 20000, 5000, 25000, ''],
        ], null, 'A2');
        $sh->getStyle('A1:L1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sh->getStyle('A1:L1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('052468');
        foreach (range('A', 'L') as $col) {
            $sh->getColumnDimension($col)->setAutoSize(true);
        }
        $sh->freezePane('A2');

        $aide = $c->createSheet()->setTitle("Mode d'emploi");
        $aide->fromArray(array_map(fn ($l) => [$l], [
            'Une ligne par vente. Les deux lignes d\'exemple de la feuille « Réservations » sont à remplacer.',
            'Obligatoire : Date de vente, Client (qui paie), Prix de vente.',
            'Date : jour/mois/année (05/01/2026). Sans année, celle choisie à l\'import est prise.',
            'Téléphone : sert à retrouver le client s\'il existe déjà ; sinon il est créé.',
            'Voyageur : vide = le client voyage lui-même.',
            'Type : Billet, Assurance ou Visa. Un visa devient une demande de visa ; les hôtels et voitures se saisissent dans l\'application.',
            'Prix d\'achat et Frais : restent internes, jamais montrés au client.',
            'Déjà payé : une indication seulement. Rien n\'est encaissé automatiquement : après l\'import,',
            'ouvrez « Ventes sans facture » pour dire ce qui est réellement payé.',
            'Une vente déjà importée (même voyageur, même PNR ou même date) n\'est jamais recréée.',
        ]), null, 'A1');
        $aide->getColumnDimension('A')->setWidth(110);
        $c->setActiveSheetIndex(0);

        return response()->streamDownload(fn () => (new Xlsx($c))->save('php://output'), 'modele-import-reservations.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** POST /reservations/import/verifier : ce que l'import ferait, sans rien écrire. */
    public function verifier(Request $request)
    {
        return $this->traiter($request, false);
    }

    /** POST /reservations/import : écrit les ventes nouvelles. */
    public function importer(Request $request)
    {
        return DB::transaction(fn () => $this->traiter($request, true));
    }

    private function traiter(Request $request, bool $ecrire)
    {
        $request->validate([
            'fichier' => 'required|file|mimes:xlsx,xls|max:5120',
            'feuille' => 'nullable|string|max:100',
            'annee' => 'nullable|integer|min:2015|max:' . (now()->year + 1),
        ], [
            'fichier.required' => 'Choisissez un fichier Excel.',
            'fichier.mimes' => 'Le fichier doit être un classeur Excel (.xlsx ou .xls).',
            'fichier.max' => 'Le fichier dépasse 5 Mo.',
        ]);
        $fichier = $request->file('fichier');
        $chemin = $fichier->getRealPath();
        try {
            $feuilles = ImportVentes::feuilles($chemin);
            $feuille = $request->filled('feuille') && in_array($request->feuille, $feuilles, true) ? $request->feuille : null;
            $lu = ImportVentes::lire($chemin, (int) ($request->annee ?: now()->year), $feuille);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['fichier' => [$e->getMessage()]]], 422);
        }
        $bilan = (new ImportVentes())->importer($lu['lignes'], (int) tenant_id(), mb_substr($fichier->getClientOriginalName(), 0, 150), $ecrire);

        $apercu = array_map(fn ($l) => [
            'ligne' => $l['ligne'], 'date' => $l['date'], 'client' => $l['payeur'], 'voyageur' => $l['benef'] !== $l['payeur'] ? $l['benef'] : null,
            'type' => ImportVentes::estVisa($l) ? 'evisa' : ($l['assurance'] ? 'assurance' : ($l['type_inconnu'] ?? 'billet_avion')), 'libelle' => $l['itin'], 'pnr' => $l['pnr'] ?: null,
            'total' => $l['total'], 'indication' => $l['indication'], 'etat' => $bilan['etats'][$l['ligne']] ?? 'a_verifier',
        ], $lu['lignes']);

        return response()->json([
            'format' => $lu['format'], 'feuilles' => $feuilles, 'feuille' => $feuille ?? ($feuilles[0] ?? null), 'ecrit' => $ecrire,
            'lignes' => count($lu['lignes']), 'nouvelles' => $bilan['nouvelles'], 'visas' => $bilan['visas'], 'connues' => $bilan['connues'], 'corrigees' => $bilan['corrigees'],
            'corbeille' => $bilan['supprimees'], 'a_verifier' => $bilan['a_verifier'], 'apercu' => array_slice($apercu, 0, 300),
        ]);
    }
}
