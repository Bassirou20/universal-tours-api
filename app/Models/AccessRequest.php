<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccessRequest extends Model
{
    use HasFactory;

    const STATUT_PENDING   = 'pending';
    const STATUT_CONTACTED = 'contacted';
    const STATUT_APPROVED  = 'approved';
    const STATUT_REFUSED   = 'refused';

    /** Demande d'accès (formulaire de contact) ou demande de la démo vidéo. */
    const TYPE_ACCES = 'acces';
    const TYPE_DEMO  = 'demo';

    protected $hidden = ['demo_token_hash'];

    protected $fillable = [
        'type',
        'nom',
        'prenom',
        'email',
        'telephone',
        'societe',
        'message',
        'statut',
        'admin_notes',
        'ip_address',
        'user_agent',
        'demo_token_hash',
        'demo_expire_le',
        'demo_envoyee_le',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'demo_expire_le' => 'datetime',
        'demo_envoyee_le' => 'datetime',
    ];

    /** Seule l'empreinte du lien est enregistrée : une copie de la base n'ouvre aucune démo. */
    public static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }

    public function getFullNameAttribute(): string
    {
        return trim(($this->prenom ?? '') . ' ' . ($this->nom ?? ''));
    }
}
