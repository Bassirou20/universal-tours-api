<?php

namespace App\Models;

use App\Casts\Confidentiel;
use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Personne concernée par une demande de visa : identité, passeport, photo et
 * décision individuelle (dans une famille, un visa peut être refusé seul).
 */
class DemandeVisaDemandeur extends Model
{
    use BelongsToAgency;

    protected $table = 'demandes_visa_demandeurs';

    public const DECISIONS = ['en_attente', 'accorde', 'refuse'];

    protected $fillable = [
        'agency_id', 'demande_visa_id', 'position',
        'nom', 'prenom', 'sexe', 'date_naissance', 'lieu_naissance', 'nationalite', 'profession', 'situation_familiale',
        'telephone', 'email', 'adresse',
        'passeport_numero', 'passeport_delivrance', 'passeport_expiration', 'passeport_lieu',
        'decision', 'visa_numero', 'visa_debut', 'visa_fin', 'motif_refus', 'notes',
    ];

    protected $casts = [
        'passeport_numero'     => Confidentiel::class,
        'date_naissance'       => 'date:Y-m-d',
        'passeport_delivrance' => 'date:Y-m-d',
        'passeport_expiration' => 'date:Y-m-d',
        'visa_debut'           => 'date:Y-m-d',
        'visa_fin'             => 'date:Y-m-d',
        'position'             => 'integer',
    ];

    // Le chemin du fichier ne sort jamais : la photo passe par une route sécurisée.
    protected $hidden = ['photo_path', 'passeport_index'];
    protected $appends = ['has_photo'];

    public function demande(): BelongsTo
    {
        return $this->belongsTo(DemandeVisa::class, 'demande_visa_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EvisaDocument::class, 'demandeur_id');
    }

    public function getHasPhotoAttribute(): bool
    {
        return filled($this->photo_path);
    }
}
