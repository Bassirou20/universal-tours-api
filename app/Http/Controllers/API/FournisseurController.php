<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\FournisseurResource;
use App\Models\Fournisseur;
use Illuminate\Http\Request;

class FournisseurController extends Controller
{
    /**
     * Display a listing of the suppliers.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $perPage = (int) $request->get('per_page', 10);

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

        if ($search = $request->get('search')) {
            $q->where(function ($qq) use ($search) {
                $qq->where('nom', 'like', "%$search%")
                   ->orWhere('email', 'like', "%$search%")
                   ->orWhere('telephone', 'like', "%$search%");
            });
        }

        $page = $q->paginate($perPage);

        // Transform in-place : conserve la forme paginator native, masque les
        // colonnes internes (le modèle est en guarded=['id'] → tout sérialisait).
        $page->getCollection()->transform(fn (Fournisseur $f) => new FournisseurResource($f));

        return $page;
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
            'email' => ['nullable', 'email', 'max:255', \Illuminate\Validation\Rule::unique('fournisseurs', 'email')->where('agency_id', tenant_id())],
            'telephone' => 'nullable|string|max:30',
            'site_web' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Fournisseur::TYPES))],
        ]);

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
            'email' => ['nullable', 'email', 'max:255', \Illuminate\Validation\Rule::unique('fournisseurs', 'email')->where('agency_id', tenant_id())->ignore($fournisseur->id)],
            'telephone' => 'nullable|string|max:30',
            'site_web' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Fournisseur::TYPES))],
        ]);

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