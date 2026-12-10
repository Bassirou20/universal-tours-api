<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Document échangé sur un dossier suivi : remis par l'agence (billet, voucher…)
 * ou envoyé par le client (justificatif de paiement à vérifier).
 * Fichier sur disque PRIVÉ : jamais d'URL directe.
 */
class DocumentSuivi extends Model
{
    use BelongsToAgency;

    protected $table = 'documents_suivi';

    public const ORIGINE_AGENCE = 'agence';
    public const ORIGINE_CLIENT = 'client';

    public const CATEGORIES_AGENCE = ['billet', 'voucher', 'assurance', 'visa', 'programme', 'autre'];
    public const JUSTIFICATIF = 'justificatif_paiement';

    public const EN_VERIFICATION = 'en_verification';
    public const VALIDE = 'valide';
    public const REFUSE = 'refuse';

    protected $fillable = [
        'agency_id', 'reservation_id', 'demande_visa_id', 'dossier_id', 'lien_id', 'origine', 'categorie', 'label',
        'path', 'disk', 'original_name', 'mime_type', 'size', 'visible_client',
        'montant', 'statut', 'motif', 'paiement_id', 'traite_par', 'traite_le', 'uploaded_by',
    ];

    protected $hidden = ['path', 'disk', 'agency_id'];

    protected $casts = [
        'visible_client' => 'boolean', 'montant' => 'float', 'size' => 'integer', 'traite_le' => 'datetime',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function demandeVisa(): BelongsTo
    {
        return $this->belongsTo(DemandeVisa::class, 'demande_visa_id');
    }

    /** Dossier client entier (lien de suivi du dossier). */
    public function dossierClient(): BelongsTo
    {
        return $this->belongsTo(Dossier::class, 'dossier_id');
    }

    /** Ce que le document concerne : une réservation, une demande de visa ou un dossier client. */
    public function dossier(): Reservation|DemandeVisa|Dossier|null
    {
        return $this->reservation_id ? $this->reservation : ($this->demande_visa_id ? $this->demandeVisa : $this->dossierClient);
    }
}
