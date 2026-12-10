<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pièce justificative d'un dossier e-visa.
 *
 * Multi-tenant (BelongsToAgency) : toute requête est filtrée par agency_id.
 * Le fichier physique est stocké sur un disque PRIVÉ (`local`) — jamais exposé
 * directement ; le téléchargement passe par EvisaDocumentController@download.
 */
class EvisaDocument extends Model
{
    use BelongsToAgency;

    /* ── Types de pièces (checklist imposée) ─────────────────────────────── */
    public const TYPE_PASSEPORT           = 'passeport';
    public const TYPE_PHOTO_IDENTITE      = 'photo_identite';
    public const TYPE_JUSTIFICATIF_VOYAGE = 'justificatif_voyage';
    public const TYPE_FORMULAIRE          = 'formulaire';
    public const TYPE_AUTRE               = 'autre';

    public const TYPES = [
        self::TYPE_PASSEPORT,
        self::TYPE_PHOTO_IDENTITE,
        self::TYPE_JUSTIFICATIF_VOYAGE,
        self::TYPE_FORMULAIRE,
        self::TYPE_AUTRE,
    ];

    /* ── Statuts de validation ───────────────────────────────────────────── */
    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_RECU       = 'recu';
    public const STATUT_VALIDE     = 'valide';
    public const STATUT_REJETE     = 'rejete';

    public const STATUTS = [
        self::STATUT_EN_ATTENTE,
        self::STATUT_RECU,
        self::STATUT_VALIDE,
        self::STATUT_REJETE,
    ];

    protected $fillable = [
        'agency_id',
        'reservation_id',
        'demande_visa_id',
        'demandeur_id',
        'client_id',
        'type',
        'label',
        'path',
        'disk',
        'original_name',
        'mime_type',
        'size',
        'statut',
        'uploaded_by',
        'notes',
        'depose_par_client',
        'motif_rejet',
    ];

    protected $casts = [
        'size' => 'integer',
        'depose_par_client' => 'boolean',
    ];

    public function demandeVisa(): BelongsTo
    {
        return $this->belongsTo(DemandeVisa::class, 'demande_visa_id');
    }

    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(DemandeVisaDemandeur::class, 'demandeur_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
