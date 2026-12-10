<?php

namespace App\Http\Resources;

use App\Support\Createur;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Représentation publique d'un Client renvoyée par l'API.
 *
 * On expose UNIQUEMENT les champs consommés par le frontend afin d'éviter
 * toute sur-exposition (ex. agency_id interne, deleted_at du soft-delete).
 * Si un nouveau champ doit apparaître côté client, il faut l'ajouter ici
 * explicitement : c'est le contrat de sortie unique du modèle Client.
 *
 * @mixin \App\Models\Client
 */
class ClientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'nom'        => $this->nom,
            'prenom'     => $this->prenom,
            'email'      => $this->email,
            'telephone'  => $this->telephone,
            'adresse'    => $this->adresse,
            'pays'       => $this->pays,
            'notes'      => $this->notes,
            'date_naissance'       => $this->date_naissance?->toDateString(),
            'passeport_numero'     => $this->passeport_numero,
            'passeport_expiration' => $this->passeport_expiration?->toDateString(),
            'createur'   => Createur::de($this->resource),
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
