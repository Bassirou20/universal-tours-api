<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrat de sortie d'une pièce e-visa.
 *
 * Sécurité : on N'EXPOSE JAMAIS `path` / `disk` / `agency_id` (chemin
 * physique interne + colonne tenant). Le fichier se récupère uniquement via
 * l'URL `download_url` (endpoint authentifié + scellé par tenant).
 */
class EvisaDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'reservation_id' => $this->reservation_id,
            'demande_visa_id' => $this->demande_visa_id,
            'demandeur_id'   => $this->demandeur_id,
            'client_id'      => $this->client_id,
            'type'           => $this->type,
            'label'          => $this->label,
            'statut'         => $this->statut,
            'original_name'  => $this->original_name,
            'mime_type'      => $this->mime_type,
            'size'           => $this->size,
            'notes'          => $this->notes,
            'depose_par_client' => (bool) $this->depose_par_client,
            'motif_rejet'    => $this->motif_rejet,
            'uploaded_by'    => $this->uploaded_by,
            'download_url'   => url("/api/evisa-documents/{$this->id}/download"),
            'created_at'     => optional($this->created_at)->toISOString(),
            'updated_at'     => optional($this->updated_at)->toISOString(),
        ];
    }
}
