<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Modèle Agency — représente une agence cliente du SaaS Hironda.
 *
 * Chaque agence est isolée : ses données (clients, réservations, factures...)
 * sont scopées via la colonne `agency_id` sur les tables métier.
 *
 * @property int          $id
 * @property string       $name
 * @property string       $slug
 * @property string       $ref_prefix
 * @property string|null  $email_contact
 * @property string|null  $phone
 * @property string|null  $address
 * @property string|null  $logo_url
 * @property string|null  $invoice_footer
 * @property string       $timezone
 * @property string       $currency
 * @property string       $language
 * @property string       $plan
 * @property string       $status
 * @property \Carbon\Carbon|null $trial_ends_at
 * @property \Carbon\Carbon|null $subscribed_at
 * @property \Carbon\Carbon|null $next_billing_at
 * @property int|null     $owner_id
 */
class Agency extends Model
{
    use HasFactory, SoftDeletes;

    // ── Constantes pour éviter les magic strings ─────────────────────────────

    /** Logo de Hironda (dans public/), pour les documents d'une agence qui n'a pas encore le sien. */
    public const LOGO_PAR_DEFAUT = 'email/hironda-logo.png';

    public const STATUS_TRIAL     = 'trial';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_PAST_DUE  = 'past_due';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CANCELED  = 'canceled';

    /** Statuts qui donnent accès à l'application. */
    public const STATUTS_EN_SERVICE = [self::STATUS_TRIAL, self::STATUS_ACTIVE, self::STATUS_PAST_DUE];

    public const PLAN_TRIAL      = 'trial';
    public const PLAN_STANDARD   = 'standard'; // affichée « Basic »
    public const PLAN_PRO        = 'pro';
    public const PLAN_PREMIUM    = 'premium';
    public const PLAN_ENTERPRISE = 'enterprise';

    // ── Mass assignment ──────────────────────────────────────────────────────

    protected $fillable = [
        'name',
        'slug',
        'ref_prefix',
        'email_contact',
        'phone',
        'address',
        'logo_url',
        'invoice_footer',
        // Tampon « Payée », « À régler »… sur la facture : non par défaut
        'facture_afficher_statut',
        // Mentions légales et coordonnées de paiement (factures / devis PDF)
        'legal_mentions',
        'paiement_mobile',
        'paiement_virement',
        'paiement_especes',
        'paiement_whatsapp',
        // TVA sur les frais de l'agence, ajoutée au prix (désactivée par défaut)
        'tva_active',
        'tva_taux',
        'tva_fournisseur_id',
        'timezone',
        'currency',
        'language',
        'primary_color',
        'cotation_reglages',
        'tache_reglages',
        'voyage_reglages',
        'doublons_ignores',
        'regroupements_ignores',
        'plan',
        'status',
        'trial_ends_at',
        'subscribed_at',
        'next_billing_at',
        'owner_id',
    ];

    /**
     * Listes internes : inutile de les envoyer avec chaque session.
     * Le cachet reste privé : on dit seulement s'il existe (has_cachet, dans /agency/me).
     */
    protected $hidden = ['regroupements_ignores', 'cachet_path'];

    protected $casts = [
        'cotation_reglages' => 'array',
        'tache_reglages' => 'array',
        'tva_active' => 'boolean',
        'facture_afficher_statut' => 'boolean',
        'tva_taux' => 'float',
        'voyage_reglages' => 'array',
        'doublons_ignores' => 'array',
        'regroupements_ignores' => 'array',
        'trial_ends_at'   => 'datetime',
        'subscribed_at'   => 'datetime',
        'next_billing_at' => 'datetime',
    ];

    // ── Relations ────────────────────────────────────────────────────────────

    /**
     * Propriétaire de l'agence (rôle "owner").
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Tous les utilisateurs membres de cette agence.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'agency_id');
    }

    // ── Helpers métier ───────────────────────────────────────────────────────

    /**
     * L'agence est-elle en période d'essai ?
     */
    public function isTrial(): bool
    {
        return $this->status === self::STATUS_TRIAL;
    }

    /**
     * L'agence est-elle pleinement active (paiement à jour) ?
     */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * L'agence peut-elle accéder à l'application ?
     * (trial, active, past_due → OUI ; suspended, canceled → NON)
     */
    public function canAccessApp(): bool
    {
        return in_array($this->status, self::STATUTS_EN_SERVICE, true);
    }

    /**
     * Agences qui travaillent encore dans l'application, pour les tâches
     * automatiques (relances, résumé du soir, rappels…) : essai en cours,
     * active ou en retard de paiement. Un essai terminé est exclu : l'agence
     * ne peut plus que consulter, inutile de lui empiler des notifications.
     */
    public function scopeEnService($query)
    {
        return $query->whereIn('status', self::STATUTS_EN_SERVICE)
            ->where(fn ($q) => $q->where('status', '!=', self::STATUS_TRIAL)
                ->orWhereNull('trial_ends_at')
                ->orWhere('trial_ends_at', '>', now()));
    }

    /**
     * L'essai est-il expiré ?
     */
    public function isTrialExpired(): bool
    {
        return $this->isTrial()
            && $this->trial_ends_at
            && $this->trial_ends_at->isPast();
    }

    /**
     * L'accès payant est-il échu (au-delà de la période de grâce) ?
     *
     * Filet de sécurité INDÉPENDANT du cron `subscriptions:scan` : si l'agence
     * est active/past_due mais que `next_billing_at` + grace_days est dépassé,
     * on considère l'accès comme échu même si le scheduler n'a pas (encore)
     * basculé le statut en `suspended`. Évite qu'un abonnement non renouvelé
     * reste utilisable indéfiniment si le cron ne tourne pas en production.
     */
    /**
     * Chemin physique du logo pour les PDF (DomPDF n'accède pas au réseau).
     * Tant que l'agence n'a pas mis le sien, celui de Hironda (son nom reste écrit à côté).
     * null seulement si son fichier est introuvable : le PDF affiche alors son nom.
     */
    public function logoFilePath(): ?string
    {
        if (! $this->logo_url) {
            return public_path(self::LOGO_PAR_DEFAUT);
        }
        if (preg_match('#/storage/(.+)$#', $this->logo_url, $m)) {
            $path = storage_path('app/public/' . $m[1]);
            return file_exists($path) ? $path : null;
        }
        return null;
    }

    /**
     * Chemin physique du cachet et de la signature (PNG transparent) pour les PDF.
     * null si l'agence n'en a pas : les PDF gardent alors la case vide habituelle.
     */
    public function cachetFilePath(): ?string
    {
        if (! $this->cachet_path) {
            return null;
        }
        $disque = Storage::disk('local');

        return $disque->exists($this->cachet_path) ? $disque->path($this->cachet_path) : null;
    }

    /**
     * Coordonnées de paiement renseignées, prêtes à afficher sur les PDF.
     * @return array<string, string> libellé => valeur
     */
    public function paymentMethods(): array
    {
        return array_filter([
            'Wave / Orange Money' => $this->paiement_mobile,
            'Virement'            => $this->paiement_virement,
            'Espèces'             => $this->paiement_especes,
            'WhatsApp'            => $this->paiement_whatsapp,
        ], fn ($v) => filled($v));
    }

    public function isPaidAccessExpired(): bool
    {
        if (! in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_PAST_DUE], true)) {
            return false;
        }
        if (! $this->next_billing_at) {
            return false;
        }
        $grace = (int) config('billing.grace_days', 7);
        return $this->next_billing_at->copy()->addDays($grace)->isPast();
    }

    /**
     * Nombre de jours restants avant la fin de l'essai.
     * - null si l'agence n'est pas en essai (ou pas de date)
     * - 0 si l'essai est déjà expiré
     */
    public function daysLeftInTrial(): ?int
    {
        if (! $this->isTrial() || ! $this->trial_ends_at) {
            return null;
        }
        if ($this->trial_ends_at->isPast()) {
            return 0;
        }
        // ceil pour qu'il reste "1 jour" tant qu'on n'a pas dépassé l'échéance
        return (int) ceil(now()->floatDiffInDays($this->trial_ends_at));
    }

    // ── Accès & limites selon la formule (plan) ──────────────────────────────

    /**
     * Configuration de limites de la formule courante (cf config/billing.php).
     * Retombe sur "inconnue" (le plus restrictif) si le plan est inconnu, afin
     * de "fail closed" plutôt que de tout débloquer par défaut.
     *
     * @return array{max_users: int|null, modules: string[]}
     */
    public function planLimits(): array
    {
        $limits = config('billing.limits', []);

        return $limits[$this->plan]
            ?? $limits['inconnue']
            ?? ['max_users' => 1, 'modules' => []];
    }

    /**
     * Nombre maximum d'utilisateurs autorisé par la formule (null = illimité).
     */
    public function userLimit(): ?int
    {
        $max = $this->planLimits()['max_users'] ?? null;

        return $max === null ? null : (int) $max;
    }

    /**
     * Modules premium débloqués par la formule.
     *
     * @return string[]
     */
    public function planModules(): array
    {
        return (array) ($this->planLimits()['modules'] ?? []);
    }

    /**
     * La formule courante débloque-t-elle ce module premium ?
     */
    public function hasModule(string $module): bool
    {
        return in_array($module, $this->planModules(), true);
    }

    /**
     * Nombre d'utilisateurs ACTIFS de l'agence (les comptes désactivés ne
     * consomment pas de siège → désactiver un user libère une place).
     */
    public function activeUsersCount(): int
    {
        return $this->users()->where('actif', true)->count();
    }

    /**
     * Peut-on encore créer un utilisateur sans dépasser le quota de la formule ?
     * (compte les utilisateurs actifs, owner inclus)
     */
    public function canAddUser(): bool
    {
        $limit = $this->userLimit();
        if ($limit === null) {
            return true; // illimité
        }

        return $this->activeUsersCount() < $limit;
    }
}
