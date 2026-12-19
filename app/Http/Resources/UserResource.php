<?php

namespace App\Http\Resources;

use App\Services\DoubleVerification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrat de sortie d'un User.
 *
 * SÉCURITÉ : on n'expose JAMAIS les secrets. `password` / `remember_token`
 * sont déjà masqués par $hidden, mais `email_verification_token` (fillable)
 * fuitait jusqu'ici dans les réponses brutes `response()->json($user)`.
 * Cette ressource ferme la fuite en n'exposant qu'une liste blanche de champs.
 *
 * @mixin \App\Models\User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                   => $this->id,
            'agency_id'            => $this->agency_id,
            'prenom'               => $this->prenom,
            'nom'                  => $this->nom,
            'email'                => $this->email,
            'telephone'            => $this->telephone,
            'photo_url'            => $this->photo_url,
            'role'                 => $this->role,
            'actif'                => (bool) $this->actif,
            'must_change_password' => (bool) $this->must_change_password,
            'double_verification'  => DoubleVerification::active($this->resource),
            'email_verified_at'    => $this->email_verified_at,
            'last_login_at'        => $this->last_login_at,
            'created_at'           => $this->created_at,
            'updated_at'           => $this->updated_at,
        ];
    }
}
