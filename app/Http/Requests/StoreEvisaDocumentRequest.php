<?php

namespace App\Http\Requests;

use App\Models\EvisaDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEvisaDocumentRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            // 5 Mo max ; uniquement les formats acceptés par les consulats.
            // `mimetypes` valide le contenu réel (magic bytes), pas seulement
            // l'extension : un .exe renommé .pdf est ainsi rejeté.
            'file'   => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:5120'],
            'type'   => ['required', Rule::in(EvisaDocument::TYPES)],
            'label'  => ['nullable', 'string', 'max:150'],
            'statut' => ['nullable', Rule::in(EvisaDocument::STATUTS)],
            'notes'  => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required'  => 'Aucun fichier reçu.',
            'file.mimes'     => 'Format non autorisé. Formats acceptés : PDF, JPG, PNG.',
            'file.mimetypes' => 'Le contenu du fichier ne correspond pas à un PDF ou une image valide.',
            'file.max'       => 'Le fichier ne doit pas dépasser 5 Mo.',
            'type.in'       => 'Type de pièce invalide.',
            'statut.in'     => 'Statut de validation invalide.',
        ];
    }
}
