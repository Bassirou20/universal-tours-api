<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Demande du super-admin pour entrer dans une agence et y régler un problème. Le
 * propriétaire l'accorde pour quelques heures, la refuse, ou y met fin quand il veut.
 * Sans accès accordé et encore valable, le super-admin ne peut pas ouvrir l'agence
 * (SetTenantContext). Les actions de plateforme (paiement reçu, suspension…) n'en
 * dépendent pas.
 *
 * Pas de scope d'agence : le super-admin lit les demandes de toutes les agences, et
 * l'agence seulement les siennes (filtre explicite dans AccesSupportController).
 */
class AccesSupport extends Model
{
    protected $table = 'acces_support';

    public const EN_ATTENTE = 'en_attente';
    public const ACCORDEE = 'accordee';
    public const REFUSEE = 'refusee';
    public const TERMINEE = 'terminee';
    public const ANNULEE = 'annulee';

    /** Durées proposées, en heures. */
    public const DUREES = [1, 4, 24];

    /** Une demande sans réponse ne vaut plus rien après ce délai. */
    public const HEURES_ATTENTE = 48;

    protected $fillable = ['agency_id', 'demande_par', 'motif', 'duree_heures', 'statut', 'decide_par', 'decide_le', 'reponse', 'expire_le', 'termine_le'];

    protected $casts = ['decide_le' => 'datetime', 'expire_le' => 'datetime', 'termine_le' => 'datetime', 'duree_heures' => 'integer'];

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'demande_par');
    }

    public function decideur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decide_par');
    }

    /** Accès accordé et pas encore fini. */
    public function scopeOuvert(Builder $q): Builder
    {
        return $q->where('statut', self::ACCORDEE)->where('expire_le', '>', now());
    }

    /** Demande qui attend encore une réponse. */
    public function scopeEnAttente(Builder $q): Builder
    {
        return $q->where('statut', self::EN_ATTENTE)->where('created_at', '>', now()->subHours(self::HEURES_ATTENTE));
    }

    /** Le super-admin peut-il ouvrir cette agence maintenant ? */
    public static function permis(int $agencyId, int $userId): bool
    {
        return self::query()->ouvert()->where('agency_id', $agencyId)->where('demande_par', $userId)->exists();
    }

    /**
     * Qui répond : le propriétaire ; s'il n'y en a plus d'actif, les administrateurs.
     *
     * @return Collection<int, User>
     */
    public static function decideurs(Agency $agency): Collection
    {
        $actifs = User::query()->where('agency_id', $agency->id)->where('actif', true);
        $proprietaires = (clone $actifs)->where('role', User::ROLE_OWNER)->get();

        return $proprietaires->isNotEmpty() ? $proprietaires : (clone $actifs)->where('role', User::ROLE_ADMIN)->get();
    }

    /** État tel qu'on le montre : une demande trop vieille ou un accès fini sont « expirés ». */
    public function etat(): string
    {
        return match (true) {
            $this->statut === self::EN_ATTENTE && $this->created_at?->lte(now()->subHours(self::HEURES_ATTENTE)) => 'expiree',
            $this->statut === self::ACCORDEE && $this->expire_le?->lte(now()) => 'expiree',
            default => $this->statut,
        };
    }

    public function presenter(): array
    {
        $nom = fn (?User $u) => $u ? (trim("{$u->prenom} {$u->nom}") ?: $u->email) : null;

        return [
            'id' => $this->id, 'agency_id' => $this->agency_id, 'motif' => $this->motif, 'duree_heures' => $this->duree_heures,
            'etat' => $this->etat(), 'demande_le' => $this->created_at?->toIso8601String(), 'demande_par' => $nom($this->demandeur),
            'decide_le' => $this->decide_le?->toIso8601String(), 'decide_par' => $nom($this->decideur), 'reponse' => $this->reponse,
            'expire_le' => $this->expire_le?->toIso8601String(), 'termine_le' => $this->termine_le?->toIso8601String(),
        ];
    }
}
