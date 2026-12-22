<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int          $id
 * @property int|null     $agency_id  NULL pour les super_admin uniquement.
 * @property string       $nom
 * @property string       $prenom
 * @property string       $email
 * @property string       $role        super_admin|owner|admin|agent
 * @property bool         $actif
 * @property \Carbon\Carbon|null $last_login_at
 * @property bool         $must_change_password
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    // ── Constantes de rôles ──────────────────────────────────────────────────
    /** Numéro WhatsApp : chiffres, espaces et indicatif. */
    public const REGLE_TELEPHONE = ['nullable', 'string', 'max:30', 'regex:/^\+?[\d\s().-]{8,29}$/'];

    public const ROLE_SUPER_ADMIN = 'super_admin';   // agency_id NULL, voit tout
    public const ROLE_OWNER       = 'owner';         // Propriétaire d'une agence
    public const ROLE_ADMIN       = 'admin';         // Admin d'agence
    public const ROLE_AGENT       = 'agent';         // Agent classique
    public const ROLE_COMPTABLE   = 'comptable';     // Finances ; consulte le reste sans le modifier

    /** Qui gère l'argent de l'agence : annulations, chiffre d'affaires, marges, tri des factures. */
    public const ROLES_FINANCES = [self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_SUPER_ADMIN, self::ROLE_COMPTABLE];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'agency_id',
        'nom', 'prenom', 'email', 'telephone', 'password', 'role',
        'actif', 'last_login_at', 'must_change_password',
        'email_verified_at', 'email_verification_token',
    ];

    protected $hidden = [
        'password', 'remember_token',
        // SÉCURITÉ : ce token sert à valider l'email via un lien secret.
        // S'il fuitait dans une réponse JSON (signup/verifyEmail renvoient le
        // user brut), un tiers pourrait « vérifier » l'email à la place du
        // propriétaire. On le masque donc systématiquement à la sérialisation.
        'email_verification_token',
        // Identifiant Google du compte relié : inutile au front, pas d'exposition.
        'google_id',
        // Double vérification et appareils : jamais dans une réponse
        'double_secret', 'double_codes', 'double_active_le', 'double_dernier_pas', 'appareils', 'email_verification_envoye_le',
        // Chemin interne du fichier : le front reçoit l'adresse complète (photo_url).
        'photo_path',
    ];

    /** Adresse de la photo de profil, calculée à partir du chemin enregistré. */
    protected $appends = ['photo_url'];

    protected $casts = [
        'email_verified_at'    => 'datetime',
        'last_login_at'        => 'datetime',
        'must_change_password' => 'boolean',
        'actif'                => 'boolean',
        'double_secret'        => 'encrypted',
        'double_codes'         => 'encrypted:array',
        'double_active_le'     => 'datetime',
        'appareils'            => 'array',
        'email_verification_envoye_le' => 'datetime',
    ];

    /** Adresse publique de la photo de profil (null sans photo). */
    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    // ── Relations ────────────────────────────────────────────────────────────

    /**
     * Agence à laquelle appartient ce user.
     * NULL si super_admin (qui peut accéder à toutes les agences).
     */
    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    // ── Helpers métier ───────────────────────────────────────────────────────

    /**
     * Le user est-il un super-admin de la plateforme ?
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    /**
     * Le user est-il propriétaire de son agence ?
     */
    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    /**
     * Le user a-t-il des droits administratifs sur son agence
     * (owner ou admin) ?
     */
    public function isAdmin(): bool
    {
        return in_array($this->role, [self::ROLE_OWNER, self::ROLE_ADMIN], true);
    }

    public function isComptable(): bool
    {
        return $this->role === self::ROLE_COMPTABLE;
    }

    /** Responsable ou comptable : les droits sur l'argent. */
    public function gereLesFinances(): bool
    {
        return in_array($this->role, self::ROLES_FINANCES, true);
    }
}
