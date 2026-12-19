<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProduitRequest;
use App\Http\Requests\UpdateProduitRequest;
use App\Http\Resources\ProduitResource;
use App\Models\Produit;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\ProduitsImport;
use App\Exports\ProduitsExport;
// use App\Http\Requests\UpdateProduitRequest;

class ProduitController extends Controller
{
    public function index(Request $request)
    {
        $q = Produit::query()->with(Produit::AVEC_CREATEUR)->withCount(['reservations', 'forfaits'])->creePar($request->integer('cree_par') ?: null);
        if ($type = $request->get('type')) {
            $q->where('type', $type);
        }
        if ($request->filled('actif')) {
            $q->where('actif', $request->boolean('actif'));
        }
        $page = $q->orderBy('nom')->paginate(min(200, max(1, (int) $request->get('per_page', 20))));

        // Transform in-place : conserve la forme paginator native du frontend.
        $page->getCollection()->transform(fn (Produit $produit) => new ProduitResource($produit));

        return $page;
    }

    public function store(Request $request)
    {
        // dd('produit-store-called');
        // Validation des données du produit en utilisant les règles définies dans la request
        $validatedData = $request->validate([
            'type' => 'required|in:billet_avion,hotel,voiture,evenement',
            'nom' => 'required|string|max:150',
            'description' => 'nullable|string',
            'prix_base' => 'required|numeric|min:0',
            // 'devise' => 'required|string|max:10',
            'actif' => 'boolean'
        ]);

        // Création du produit avec les données validées
        $produit = Produit::create($validatedData);

        // Retourner une réponse avec le produit créé
        return response()->json([
            'message' => 'Produit créé avec succès',
            'produit' => new ProduitResource($produit)
        ], 201);
    }
    public function show(Produit $produit)
    {
        return new ProduitResource($produit->load(Produit::AVEC_CREATEUR));
    }

    public function update(UpdateProduitRequest $request, Produit $produit)
{
    $data = $request->validated();
    $produit->update($data);
    return new ProduitResource($produit);
}

    /**
     * Suppression réservée aux services jamais utilisés : sinon les réservations
     * perdraient le nom du service (et les forfaits rattachés disparaîtraient).
     */
    public function destroy(Produit $produit)
    {
        $reservations = $produit->reservations()->withTrashed()->count();
        $forfaits = $produit->forfaits()->count();
        $lignes = $produit->lignes()->count();
        if ($reservations + $forfaits + $lignes > 0) {
            $parts = array_filter([
                $reservations ? "{$reservations} réservation" . ($reservations > 1 ? 's' : '') : null,
                $forfaits ? "{$forfaits} forfait" . ($forfaits > 1 ? 's' : '') : null,
                $lignes && ! $reservations ? 'des lignes de réservation' : null,
            ]);
            return response()->json([
                'message' => 'Ce service est utilisé (' . implode(', ', $parts) . ') : désactivez-le plutôt que de le supprimer.',
                'code'    => 'produit_utilise',
            ], 422);
        }
        $produit->delete();
        return response()->noContent();
    }

    public function import(Request $request)
    {
        $request->validate(['excel' => 'required|file|mimes:xlsx,csv,xls|max:5120'], ['excel.max' => 'Le fichier ne doit pas dépasser 5 Mo.']);
        Excel::import(new ProduitsImport, $request->file('excel'));
        return response()->json(['message' => 'Import terminé']);
    }

    public function export()
    {
        return Excel::download(new ProduitsExport, 'produits.xlsx');
    }
}
