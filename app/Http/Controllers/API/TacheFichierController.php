<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Tache;
use App\Models\TacheFichier;
use App\Support\FichiersPrives;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fichiers joints aux tâches : un fichier par envoi (les limites d'envoi du serveur restent
 * loin), au plus 10 par tâche. Comme les tâches, ouverts à tous les membres de l'agence.
 */
class TacheFichierController extends Controller
{
    private const DISK = 'local';

    /** POST /taches/{tache}/fichiers (multipart : fichier) */
    public function store(Request $request, Tache $tache)
    {
        $formats = implode(',', TacheFichier::FORMATS);
        $request->validate([
            'fichier' => ['required', 'file', "mimes:{$formats}", "extensions:{$formats}", 'max:' . TacheFichier::TAILLE_MAX_KO],
        ], [
            'fichier.required'   => 'Choisissez un fichier.',
            'fichier.uploaded'   => "Le fichier n'a pas pu être reçu : il dépasse peut-être 10 Mo.",
            'fichier.mimes'      => 'Formats acceptés : PDF, photo (JPG, PNG, WEBP), Word, Excel ou texte.',
            'fichier.extensions' => 'Formats acceptés : PDF, photo (JPG, PNG, WEBP), Word, Excel ou texte.',
            'fichier.max'        => 'Le fichier dépasse 10 Mo.',
        ]);
        if ($tache->fichiers()->count() >= TacheFichier::MAX_PAR_TACHE) {
            throw ValidationException::withMessages(['fichier' => 'Une tâche garde au plus ' . TacheFichier::MAX_PAR_TACHE . ' fichiers : retirez-en un avant d\'en ajouter.']);
        }

        $file = $request->file('fichier');
        $nom = trim(str_replace(['/', '\\'], '-', $file->getClientOriginalName())) ?: 'fichier';
        $fichier = $tache->fichiers()->create([
            'agency_id'     => $tache->agency_id,
            'path'          => FichiersPrives::enregistrer($file, "taches/agency_{$tache->agency_id}/tache_{$tache->id}", self::DISK),
            'disk'          => self::DISK,
            'original_name' => mb_substr($nom, -150),
            'mime_type'     => $file->getMimeType(),
            'size'          => (int) $file->getSize(),
            'uploaded_by'   => $request->user()?->id,
        ]);

        return response()->json($fichier->presenter(), Response::HTTP_CREATED);
    }

    /** GET /taches/{tache}/fichiers/{fichier} : le fichier, sous son nom. */
    public function show(Tache $tache, TacheFichier $fichier)
    {
        $this->verifier($tache, $fichier);

        return FichiersPrives::reponse($fichier->disk, $fichier->path, $fichier->original_name);
    }

    public function destroy(Tache $tache, TacheFichier $fichier)
    {
        $this->verifier($tache, $fichier);
        Storage::disk($fichier->disk)->delete($fichier->path);
        $fichier->delete();

        return response()->noContent();
    }

    private function verifier(Tache $tache, TacheFichier $fichier): void
    {
        abort_unless($fichier->tache_id === $tache->id, 404, 'Fichier introuvable.');
    }
}
