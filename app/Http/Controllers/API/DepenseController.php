<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDepenseRequest;
use App\Http\Requests\UpdateDepenseRequest;
use App\Models\Depense;
use Illuminate\Http\Request;

class DepenseController extends Controller
{
    public function index(Request $request)
    {
        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));

        $q = Depense::query()->with(Depense::AVEC_CREATEUR)->creePar($request->integer('cree_par') ?: null);

        if ($request->filled('statut')) {
            $q->where('statut', $request->get('statut'));
        }

        if ($request->filled('reservation_id')) {
            $q->where('reservation_id', (int)$request->get('reservation_id'));
        }

        if ($request->filled('depart_id')) {
            $q->where('depart_id', (int) $request->get('depart_id'));
        }

        if ($request->filled('date_from')) {
            $q->whereDate('date_depense', '>=', $request->get('date_from'));
        }
        if ($request->filled('date_to')) {
            $q->whereDate('date_depense', '<=', $request->get('date_to'));
        }

        if ($request->filled('q')) {
            $s = $request->get('q');
            $q->where(function($w) use ($s) {
                $w->where('libelle','like',"%$s%")
                  ->orWhere('fournisseur_nom','like',"%$s%")
                  ->orWhere('reference','like',"%$s%");
            });
        }

        // Nombre par catégorie avec les autres filtres (pour les puces), puis la catégorie choisie
        $categories = (clone $q)->selectRaw('categorie, COUNT(*) AS n')->groupBy('categorie')->pluck('n', 'categorie');
        if ($request->filled('categorie')) {
            $q->where('categorie', $request->get('categorie'));
        }

        // Totaux de tout ce qui correspond aux filtres, pas seulement de la page affichée
        $t = (clone $q)->selectRaw("COUNT(*) AS nombre, COALESCE(SUM(montant), 0) AS total,
            COALESCE(SUM(CASE WHEN statut = 'en_attente' THEN montant ELSE 0 END), 0) AS a_regler")->first();

        $page = $q->with(['reservation:id,reference,type', 'depart:id,voyage_id,date_depart,deleted_at', 'depart.voyage:id,nom,deleted_at'])
            ->orderByDesc('date_depense')->orderByDesc('id')->paginate($perPage);

        return response()->json($page->toArray() + [
            'totaux' => ['nombre' => (int) $t->nombre, 'total' => (float) $t->total, 'a_regler' => (float) $t->a_regler],
            'categories' => $categories,
        ]);
    }

    public function store(StoreDepenseRequest $request)
    {
        $depense = Depense::create($request->validated());
        return response()->json($depense->load(['reservation', 'depart.voyage']), 201);
    }

    public function show(Depense $depense)
    {
        return response()->json($depense->load(['reservation', 'depart.voyage', Depense::AVEC_CREATEUR]));
    }

    public function update(UpdateDepenseRequest $request, Depense $depense)
    {
        $data = $request->validated();
        if ($depense->estAutomatique()) {
            // Montant, catégorie et réservation suivent la réservation : on ne garde
            // que le suivi du règlement (statut, mode, date) et les notes.
            $data = array_intersect_key($data, array_flip(['statut', 'mode_paiement', 'date_depense', 'notes']));
        }
        $depense->update($data);
        return response()->json($depense->load(['reservation', 'depart.voyage']));
    }

    public function destroy(Depense $depense)
    {
        if ($depense->estTva()) {
            $ref = $depense->reference ?: 'cette vente';
            return response()->json([
                'message' => "Cette dépense est la TVA de {$ref}, à reverser à l'État : elle disparaît si la vente est annulée. "
                    . 'Une fois la TVA déclarée, passez-la « payée ».',
            ], 422);
        }
        if ($depense->estAutomatique()) {
            $ref = $depense->reservation?->reference ?? ('#' . $depense->reservation_id);
            return response()->json([
                'message' => "Cette dépense est le prix d'achat de la réservation {$ref} : elle disparaît si la "
                    . "réservation est annulée, et son montant se corrige depuis la réservation.",
            ], 422);
        }
        $depense->delete();
        return response()->json(['message' => 'Dépense supprimée']);
    }
}
