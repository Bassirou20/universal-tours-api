<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use App\Support\MotDePasse;
use App\Support\Saisie;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Défense en profondeur : la route est déjà sous role:owner,admin,super_admin
     * et le contrôleur applique assertSameAgency(). On verrouille malgré tout au
     * niveau du FormRequest pour ne pas dépendre uniquement du routage.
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
        $id = $this->route('user')?->id ?? $this->route('user');

        return [
            'prenom' => ['sometimes', 'nullable', 'string', 'max:150'],
            'nom' => ['sometimes', 'required', 'string', 'max:150'],
            'telephone' => ['sometimes', ...\App\Models\User::REGLE_TELEPHONE],
            'email' => ['sometimes', 'required', Saisie::EMAIL, 'max:255', Rule::unique('users','email')->ignore($id)],
            // "agent" canonique ; "employee" toléré (legacy) et normalisé côté contrôleur.
            'role' => ['sometimes', 'required', Rule::in([User::ROLE_ADMIN, User::ROLE_AGENT, User::ROLE_COMPTABLE, 'employee'])],
            'actif' => ['sometimes', Rule::in([0,1,true,false])],
            'password' => ['sometimes','nullable','string', Password::defaults()],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => 'Un compte existe déjà avec cette adresse e-mail.'] + MotDePasse::MESSAGES;
    }
}
