<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use App\Support\MotDePasse;
use App\Support\Saisie;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Owner, admin et super_admin peuvent créer des utilisateurs. L'ancien
     * contrôle `role === 'admin'` excluait à tort l'owner (rôle le plus élevé
     * de l'agence) et le super_admin.
     */
    public function authorize(): bool
    {
        return in_array($this->user()?->role, [
            User::ROLE_OWNER,
            User::ROLE_ADMIN,
            User::ROLE_SUPER_ADMIN,
        ], true);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prenom' => ['nullable', 'string', 'max:150'],
            'nom' => ['required', 'string', 'max:150'],
            'telephone' => \App\Models\User::REGLE_TELEPHONE,
            'email' => ['required', Saisie::EMAIL, 'max:255', 'unique:users,email'],
            // "agent" est le rôle canonique ; "employee" reste accepté (legacy
            // frontend) et sera normalisé en "agent" par le contrôleur.
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_AGENT, User::ROLE_COMPTABLE, 'employee'])],
            'actif' => ['nullable', Rule::in([0,1,true,false])],
            // Facultatif : sans mot de passe, un mot de passe provisoire est créé et montré une fois
            'password' => ['nullable','string', Password::defaults()],
            'must_change_password' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => 'Un compte existe déjà avec cette adresse e-mail.'] + MotDePasse::MESSAGES;
    }
}
