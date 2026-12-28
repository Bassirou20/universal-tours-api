<?php

namespace App\Http\Controllers\API;

use App\Exports\FournisseursExport;
use App\Http\Controllers\Controller;
use App\Http\Resources\FournisseurResource;
use App\Imports\FournisseursImport;
use App\Models\Fournisseur;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class FournisseurController extends Controller
{
    /**
     * Display a listing of the suppliers.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $page = $this->requete($request)->paginate(min(200, max(1, (int) $request->get('per_page', 10))));

        // Transform in-place : conserve la forme paginator native, masque les
        // colonnes internes (le modèle est en guarded=['id'] → tout sérialisait).
        $page->getCollection()->transform(fn (Fournisseur $f) => new FournisseurResource($f));

        return $page;
    }

    /** Les fournisseurs demandés (recherche, type, créateur) et leurs achats : liste et export. */
    private function requete(Request $request): Builder
    {
        // Ce que l'agence lui a acheté (dépenses au même nom de fournisseur)
        $achats = fn ($sql) => \App\Models\Depense::withoutGlobalScopes()->selectRaw($sql)
            ->whereColumn('depenses.agency_id', 'fournisseurs.agency_id')->whereColumn('depenses.fournisseur_nom', 'fournisseurs.nom');
        $q = Fournisseur::query()->with(Fournisseur::AVEC_CREATEUR)->creePar($request->integer('cree_par') ?: null)->select('fournisseurs.*')
            ->selectSub($achats('count(*)'), 'nb_achats')
            ->selectSub($achats('coalesce(sum(montant), 0)'), 'total_achats')
            ->selectSub($achats("coalesce(sum(case when statut = 'en_attente' then montant else 0 end), 0)"), 'a_regler')
            ->orderBy('nom');

        // Filtre par type ; « aucun » : ceux dont le type n'est pas encore précisé
        if ($type = $request->get('type')) {
            $type === 'aucun' ? $q->whereNull('type') : $q->where('type', $type);
        }

        // Chaque mot doit se trouver quelque part : « lodge saloum » trouve un lodge dont la note dit Sine Saloum
        foreach (array_slice(preg_split('/\s+/u', trim((string) $request->get('search')), -1, PREG_SPLIT_NO_EMPTY), 0, 8) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $q->where(fn ($qq) => $qq->where('nom', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhere('telephone', 'like', $like)->orWhere('description', 'like', $like));
        }

        return $q;
    }

    /** GET /fournisseurs/export : les fournisseurs affichés, en Excel. */
    public function export(Request $request)
    {
        return Excel::download(new FournisseursExport($this->requete($request)), 'fournisseurs.xlsx');
    }

    /** GET /fournisseurs/import/modele : le fichier à remplir, avec la liste des types. */
    public function modele()
    {
        $c = new Spreadsheet();
        $sh = $c->getActiveSheet()->setTitle('Fournisseurs');
        $sh->fromArray(FournisseursExport::COLONNES, null, 'A1');
        $sh->getStyle('A1:F1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sh->getStyle('A1:F1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('052468');
        foreach (['A' => 32, 'B' => 24, 'C' => 20, 'D' => 30, 'E' => 28, 'F' => 44] as $col => $largeur) {
            $sh->getColumnDimension($col)->setWidth($largeur);
        }
        $sh->getStyle('C2:C500')->getNumberFormat()->setFormatCode('@'); // un téléphone n'est pas un nombre
        $choix = (new DataValidation())->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)
            ->setFormula1('"' . implode(',', Fournisseur::TYPES) . '"');
        $sh->setDataValidation('B2:B500', $choix);
        $sh->freezePane('A2');

        $aide = $c->createSheet()->setTitle("Mode d'emploi");
        $aide->fromArray(array_map(fn ($l) => [$l], [
            'Une ligne par fournisseur, dans la feuille « Fournisseurs ». Seul le nom est obligatoire.',
            'Type : à choisir dans la liste (' . implode(', ', Fournisseur::TYPES) . ').',
            'Exemple : Air Sénégal | Billets d\'avion | 33 800 00 00 | ventes@exemple.sn | exemple.sn | Paiement à 15 jours',
            'Un fournisseur déjà enregistré (même nom) n\'est pas doublé : sa fiche est complétée, rien n\'est écrasé.',
        ]), null, 'A1');
        $aide->getColumnDimension('A')->setWidth(120);
        $c->setActiveSheetIndex(0);

        return response()->streamDownload(fn () => (new Xlsx($c))->save('php://output'), 'modele-import-fournisseurs.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** POST /fournisseurs/import : ajoute les nouveaux, complète ceux déjà enregistrés. */
    public function import(Request $request)
    {
        $request->validate(['fichier' => 'required|file|extensions:xlsx,xls,csv|mimes:xlsx,xls,csv,txt|max:5120'], [
            'fichier.required' => 'Choisissez un fichier Excel ou CSV.',
            'fichier.extensions' => 'Le fichier doit être un classeur Excel (.xlsx, .xls) ou un CSV.',
            'fichier.mimes' => 'Le fichier doit être un classeur Excel (.xlsx, .xls) ou un CSV.',
            'fichier.max' => 'Le fichier dépasse 5 Mo.',
        ]);
        $import = new FournisseursImport();
        DB::transaction(fn () => Excel::import($import, $request->file('fichier')));

        return response()->json([
            'ajoutes' => $import->ajoutes, 'completes' => $import->completes, 'inchanges' => $import->inchanges,
            'erreurs' => array_slice($import->erreurs, 0, 100), 'nb_erreurs' => count($import->erreurs),
            'remarques' => array_slice($import->remarques, 0, 100),
        ]);
    }

    /**
     * Store a newly created supplier in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        // Validation des données entrées
        $validatedData = $request->validate([
            'nom' => 'required|string|max:255',
            // Email facultatif, unique seulement dans l'agence
            'email' => ['nullable', \App\Support\Saisie::EMAIL, 'max:255', \Illuminate\Validation\Rule::unique('fournisseurs', 'email')->where('agency_id', tenant_id())],
            'telephone' => ['nullable', 'string', 'max:30', \App\Support\Saisie::TELEPHONE],
            'site_web' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Fournisseur::TYPES))],
        ], ['email.unique' => "Cette adresse e-mail est déjà celle d'un de vos fournisseurs."]);

        // Création du fournisseur
        $fournisseur = Fournisseur::create($validatedData);

        // Retourne une réponse avec le fournisseur créé
        return response()->json([
            'message' => 'Fournisseur créé avec succès',
            'fournisseur' => new FournisseurResource($fournisseur)
        ], 201);
    }

    /**
     * Display the specified supplier.
     *
     * @param  \App\Models\Fournisseur  $fournisseur
     * @return \Illuminate\Http\Response
     */
    public function show(Fournisseur $fournisseur)
    {
        // Retourne les informations du fournisseur
        return response()->json(new FournisseurResource($fournisseur->load(Fournisseur::AVEC_CREATEUR)));
    }

    /**
     * Update the specified supplier in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Fournisseur  $fournisseur
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Fournisseur $fournisseur)
    {
        // Validation des données entrées
        $validatedData = $request->validate([
            'nom' => 'required|string|max:255',
            'email' => ['nullable', \App\Support\Saisie::EMAIL, 'max:255', \Illuminate\Validation\Rule::unique('fournisseurs', 'email')->where('agency_id', tenant_id())->ignore($fournisseur->id)],
            'telephone' => ['nullable', 'string', 'max:30', \App\Support\Saisie::TELEPHONE],
            'site_web' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Fournisseur::TYPES))],
        ], ['email.unique' => "Cette adresse e-mail est déjà celle d'un de vos fournisseurs."]);

        // Mise à jour du fournisseur
        $fournisseur->update($validatedData);

        // Retourner la réponse avec le fournisseur mis à jour
        return response()->json([
            'message' => 'Fournisseur mis à jour avec succès',
            'fournisseur' => new FournisseurResource($fournisseur)
        ], 200);
    }

    /**
     * Remove the specified supplier from storage.
     *
     * @param  \App\Models\Fournisseur  $fournisseur
     * @return \Illuminate\Http\Response
     */
    public function destroy(Fournisseur $fournisseur)
    {
        // Suppression du fournisseur
        $fournisseur->delete();

        return response()->json([
            'message' => 'Fournisseur supprimé avec succès'
        ], 200);
    }
}