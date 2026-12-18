<?php

namespace App\Http\Resources;

use App\Support\Createur;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrat de sortie d'un Fournisseur.
 *
 * Le modèle est en `guarded = ['id']` : sans ressource, TOUTES les colonnes
 * (dont agency_id interne) sont sérialisées. On restreint ici à la liste
 * blanche réellement consommée par le frontend.
 *
 * @mixin \App\Models\Fournisseur
 */
class FournisseurResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'nom'         => $this->nom,
            'type'        => $this->type,
            'email'       => $this->email,
            'telephone'   => $this->telephone,
            'site_web'    => $this->site_web,
            'description' => $this->description,
            'nb_achats'    => $this->when(isset($this->nb_achats), fn () => (int) $this->nb_achats),
            'total_achats' => $this->when(isset($this->total_achats), fn () => (float) $this->total_achats),
            'a_regler'     => $this->when(isset($this->a_regler), fn () => (float) $this->a_regler),
            'createur'    => Createur::de($this->resource),
            'created_at'  => $this->created_at,
            'updated_at'  => $this->updated_at,
        ];
    }
}
