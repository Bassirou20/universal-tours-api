<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ClientAvoir extends Model
{
    use LogsActivity, BelongsToAgency, GardeLeCreateur;

    public const COLONNE_CREATEUR = 'user_id';
    protected $table = 'client_avoirs';

    protected $fillable = [
        'agency_id',
        'client_id',
        'user_id',
        'facture_id',
        'paiement_id',
        'type',
        'montant',
        'solde_apres',
        'reference',
        'notes',
        'date_avoir',
        'annule_le',
        'annule_par',
        'motif_annulation',
    ];

    protected $casts = [
        'montant'     => 'decimal:2',
        'solde_apres' => 'decimal:2',
        'date_avoir'  => 'date',
        'annule_le'   => 'datetime',
    ];

    /**
     * Un mouvement annulé ne compte nulle part : toutes les requêtes l'ignorent, sauf
     * celles qui le demandent (la liste des mouvements, avec `avecAnnules`).
     */
    protected static function booted(): void
    {
        static::addGlobalScope('actifs', fn (Builder $q) => $q->whereNull($q->qualifyColumn('annule_le')));
    }

    public function scopeAvecAnnules(Builder $q): Builder
    {
        return $q->withoutGlobalScope('actifs');
    }

    /** Le détail d'un mouvement annulé reste consultable. */
    public function resolveRouteBinding($value, $field = null)
    {
        return $this->resolveRouteBindingQuery($this->newQuery()->avecAnnules(), $value, $field)->first();
    }

    /** Un avoir né de l'annulation d'une vente, ou d'un trop-perçu, ne s'annule pas seul. */
    public function annulable(): bool
    {
        return $this->annule_le === null && ! ($this->type === 'depot' && $this->paiement_id !== null);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function facture()
    {
        return $this->belongsTo(Facture::class);
    }

    public function paiement()
    {
        return $this->belongsTo(Paiement::class);
    }

    // ─── Static helpers ──────────────────────────────────────────────────────

    public static function soldeForClient(int $clientId): float
    {
        $depots       = static::where('client_id', $clientId)->where('type', 'depot')->sum('montant');
        $utilisations = static::where('client_id', $clientId)->where('type', 'utilisation')->sum('montant');
        return max(0, (float) $depots - (float) $utilisations);
    }
}
