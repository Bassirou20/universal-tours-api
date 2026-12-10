<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClientRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'nom' => 'required|string|max:100',
            'prenom' => 'nullable|string|max:100',
            // Email unique dans l'agence : deux agences peuvent avoir le même client.
            'email' => [
                'nullable',
                'email',
                'max:150',
                Rule::unique('clients', 'email')->where('agency_id', tenant_id())->whereNull('deleted_at'),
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
