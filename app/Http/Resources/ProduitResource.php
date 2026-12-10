<?php

namespace App\Http\Resources;

use App\Support\Createur;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrat de sortie d'un Produit (catalogue : billet, hôtel, voiture, événement).
 *
 * @mixin \App\Models\Produit
 */
class ProduitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'type'        => $this->type,
            'nom'         => $this->nom,
            'description' => $this->description,
            'prix_base'   => $this->prix_base,
            'devise'      => $this->devise,
            'actif'       => (bool) $this->actif,
            // Nombre d'utilisations (présent sur la liste)
            'utilisations' => $this->when(isset($this->reservations_count),
                fn () => (int) $this->reservations_count + (int) ($this->forfaits_count ?? 0)),
            'createur'    => Createur::de($this->resource),
            'created_at'  => $this->created_at,
            'updated_at'  => $this->updated_at,
        ];
    }
}
