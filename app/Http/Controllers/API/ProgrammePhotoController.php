<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\PhotosProgramme;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Photos des jours d'un programme (voyages et devis). L'image est envoyée seule et
 * reçoit un nom ; le programme enregistre ensuite ce nom dans le jour choisi.
 */
class ProgrammePhotoController extends Controller
{
    /** POST /programme-photos {photo} : 8 Mo au plus, PNG, JPG ou WebP. */
    public function store(Request $request)
    {
        $agence = $this->agence();
        $request->validate([
            'photo' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:8192',
        ], [
            'photo.required'  => 'Choisissez une photo.',
            'photo.mimes'     => 'Formats acceptés : PNG, JPG ou WebP.',
            'photo.mimetypes' => 'Formats acceptés : PNG, JPG ou WebP.',
            'photo.max'       => 'Chaque photo doit faire 8 Mo au plus.',
        ]);
        $nom = PhotosProgramme::enregistrer($agence, $request->file('photo'));
        if (! $nom) {
            throw ValidationException::withMessages(['photo' => "Cette image ne peut pas être lue. Essayez une autre photo, en JPG ou en PNG."]);
        }

        return response()->json(['nom' => $nom], 201);
    }

    /** GET /programme-photos/{nom}?vignette=1 */
    public function show(Request $request, string $nom)
    {
        $f = PhotosProgramme::fichier($this->agence(), $nom, $request->boolean('vignette'));
        abort_unless((bool) $f, 404, "Cette photo n'existe plus.");

        return response()->file($f, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    private function agence(): int
    {
        $id = Tenant::id();
        abort_unless((bool) $id, 403, "Ouvrez d'abord une agence.");

        return (int) $id;
    }
}
