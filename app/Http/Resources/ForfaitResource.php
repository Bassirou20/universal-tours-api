<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrat de sortie d'un Forfait (tarif rattaché à un événement).
 *
 * La relation `event` (un Produit de type evenement) est incluse quand elle a
 * été eager-loadée (with('event')) afin de préserver la sortie historique,
 * elle-même passée par ProduitResource pour éviter la sur-exposition.
 *
 * @mixin \App\Models\Forfait
 */
class ForfaitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->id,
            'nom'                  => $this->nom,
            'type'                 => $this->type,
            'description'          => $this->description,
            'prix'                 => $this->prix,
            'prix_adulte'          => $this->prix_adulte,
            'prix_enfant'          => $this->prix_enfant,
            'event_id'             => $this->event_id,
            'nombre_max_personnes' => $this->nombre_max_personnes,
            'actif'                => (bool) $this->actif,
            'created_at'           => $this->created_at,
            'updated_at'           => $this->updated_at,
            'event'                => new ProduitResource($this->whenLoaded('event')),
        ];
    }
}
