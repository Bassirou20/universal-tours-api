<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Voyage;
use App\Models\VoyageAffiche;
use App\Models\VoyageDepart;
use App\Services\AfficheService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Affiches d'un voyage, jointes à ses annonces. */
class VoyageAfficheController extends Controller
{
    /** POST /voyages/{voyage}/affiches (fichier, depart_id facultatif) */
    public function store(Request $request, Voyage $voyage)
    {
        $data = $request->validate([
            'fichier'   => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            'depart_id' => ['nullable', 'integer'],
        ], [
            'fichier.required' => 'Choisissez une affiche.',
            'fichier.mimes'    => "L'affiche doit être une image JPG, PNG ou WebP.",
            'fichier.max'      => "L'affiche ne doit pas dépasser 15 Mo.",
            'fichier.uploaded' => "L'affiche est trop lourde pour le serveur.",
        ]);
        $depart = $this->depart($voyage->id, $data['depart_id'] ?? null);
        if (VoyageAffiche::where('voyage_id', $voyage->id)->count() >= VoyageAffiche::MAX_PAR_VOYAGE) {
            return response()->json(['message' => 'Ce voyage a déjà ' . VoyageAffiche::MAX_PAR_VOYAGE . ' affiches : supprimez-en une.'], 422);
        }

        return response()->json(AfficheService::ajouter($voyage, $request->file('fichier'), $depart, $request->user()?->id), 201);
    }

    /** PATCH /affiches/{affiche} : toutes les dates, ou un départ précis */
    public function update(Request $request, VoyageAffiche $affiche)
    {
        $data = $request->validate(['depart_id' => ['present', 'nullable', 'integer']]);
        $affiche->update(['depart_id' => $this->depart($affiche->voyage_id, $data['depart_id'])]);

        return response()->json($affiche);
    }

    /** DELETE /affiches/{affiche} */
    public function destroy(VoyageAffiche $affiche)
    {
        $affiche->delete();

        return response()->json(['message' => 'Affiche supprimée.']);
    }

    /** GET /affiches/{affiche}/fichier?apercu=1 */
    public function fichier(Request $request, VoyageAffiche $affiche)
    {
        $chemin = $request->boolean('apercu') ? $affiche->apercu_path : $affiche->path;
        abort_unless(Storage::disk(VoyageAffiche::DISK)->exists($chemin), 404, "Le fichier de cette affiche n'existe plus.");

        return Storage::disk(VoyageAffiche::DISK)->response($chemin, null, [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function depart(int $voyageId, ?int $departId): ?int
    {
        abort_if($departId && ! VoyageDepart::whereKey($departId)->where('voyage_id', $voyageId)->exists(), 422, "Ce départ n'appartient pas à ce voyage.");

        return $departId ?: null;
    }
}
