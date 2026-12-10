<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateClientRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        // Récupère l'id du client en cours d'édition (route /clients/{client})
        $clientId = $this->route('client')?->id;

        return [
            'nom' => 'sometimes|required|string|max:100',
            'prenom' => 'nullable|string|max:100',
            // Email unique dans l'agence (en ignorant le client en cours d'édition).
            'email' => [
                'nullable',
                'email',
                'max:150',
                Rule::unique('clients', 'email')->where('agency_id', tenant_id())->whereNull('deleted_at')->ignore($clientId),
            ],
            'telephone' => 'nullable|string|max:50',
            'adresse' => 'nullable|string|max:255',
            'pays' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'date_naissance' => 'sometimes|nullable|date|before:today',
            'passeport_numero' => 'sometimes|nullable|string|max:40',
            'passeport_expiration' => 'sometimes|nullable|date',
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'Cet email est déjà celui d\'un de vos clients.',
            'date_naissance.before' => 'La date de naissance est dans le futur.',
        ];
    }
}
