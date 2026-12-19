<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateEvisaDocumentRequest;
use App\Http\Resources\EvisaDocumentResource;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\EvisaDocument;
use App\Support\FichiersPrives;
use Illuminate\Support\Facades\Storage;

/**
 * Pièces justificatives de visa (passeport, photo, justificatifs, formulaire).
 * L'upload se fait depuis la demande de visa (DemandeVisaController) ; ici :
 * vue client, téléchargement, validation et suppression.
 *
 * Isolation tenant : EvisaDocument porte l'AgencyScope → une pièce d'une autre
 * agence est introuvable (route-model-binding ⇒ 404).
 * Stockage : disque PRIVÉ `local`, accessible uniquement via download().
 */
class EvisaDocumentController extends Controller
{
    /** Toutes les pièces de visa d'un client (vue transverse à ses demandes). */
    public function clientIndex(Client $client)
    {
        $docs = EvisaDocument::where('client_id', $client->id)->orderByDesc('id')->get();

        return EvisaDocumentResource::collection($docs);
    }

    /** Téléchargement scellé. */
    public function download(EvisaDocument $document)
    {
        // Qui a ouvert le passeport de qui : écrit dans le journal de l'agence
        ActivityLog::record('document_ouvert', 'Pièce de visa ouverte : ' . ($document->original_name ?: $document->type), $document);

        return FichiersPrives::reponse($document->disk, $document->path, $document->original_name);
    }

    /** Mise à jour des métadonnées (statut de validation, libellé, notes, demandeur). */
    public function update(UpdateEvisaDocumentRequest $request, EvisaDocument $document)
    {
        $data = $request->validated();
        if (array_key_exists('demandeur_id', $data) && $data['demandeur_id'] !== null) {
            abort_unless(
                $document->demande_visa_id
                && \App\Models\DemandeVisaDemandeur::where('demande_visa_id', $document->demande_visa_id)->whereKey($data['demandeur_id'])->exists(),
                422,
                'Ce demandeur ne fait pas partie de la demande.'
            );
        }
        // Le motif n'a de sens que pour une pièce rejetée
        if (isset($data['statut']) && $data['statut'] !== EvisaDocument::STATUT_REJETE) {
            $data['motif_rejet'] = null;
        }
        $document->update($data);

        return new EvisaDocumentResource($document->fresh());
    }

    /** Suppression : fichier physique + enregistrement. */
    public function destroy(EvisaDocument $document)
    {
        if (Storage::disk($document->disk)->exists($document->path)) {
            Storage::disk($document->disk)->delete($document->path);
        }

        $document->delete();

        return response()->noContent();
    }
}
