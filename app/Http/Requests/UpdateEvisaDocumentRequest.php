<?php

namespace App\Http\Requests;

use App\Models\EvisaDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Mise à jour des métadonnées d'une pièce (PAS du fichier lui-même) :
 * principalement le statut de validation, le libellé et les notes.
 */
class UpdateEvisaDocumentRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'type'   => ['sometimes', Rule::in(EvisaDocument::TYPES)],
            'label'  => ['sometimes', 'nullable', 'string', 'max:150'],
            'statut' => ['sometimes', Rule::in(EvisaDocument::STATUTS)],
            'notes'  => ['sometimes', 'nullable', 'string', 'max:2000'],
            // Montré au client sur son lien de suivi
            'motif_rejet' => ['sometimes', 'nullable', 'string', 'max:300'],
            'demandeur_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.in'   => 'Type de pièce invalide.',
            'statut.in' => 'Statut de validation invalide.',
        ];
    }
}
