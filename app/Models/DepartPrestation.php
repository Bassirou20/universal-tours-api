<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ce que l'agence doit réserver pour un départ (hôtel, bus, guide, vol…), et où cela en est.
 * Ses règles sont dans App\Services\PrestationsDepart.
 */
class DepartPrestation extends Model
{
    use BelongsToAgency, LogsActivity, GardeLeCreateur;

    public const A_RESERVER = 'a_reserver';
    public const EN_ATTENTE = 'en_attente'; // demandée, le fournisseur n'a pas encore répondu
    public const OPTION     = 'option';     // gardée jusqu'à une date
    public const RESERVEE   = 'reservee';
    public const STATUTS    = [self::A_RESERVER, self::EN_ATTENTE, self::OPTION, self::RESERVEE];

    /** Les mêmes que dans une cotation : ses lignes deviennent des prestations. */
    public const CATEGORIES = CotationLigne::CATEGORIES;

    protected $fillable = [
        'agency_id', 'depart_id', 'inscription_id', 'categorie', 'libelle', 'detail', 'date_debut', 'date_fin', 'heure', 'lieu',
        'fournisseur_id', 'fournisseur_nom', 'statut', 'option_jusqu_au', 'numero_confirmation', 'remarques', 'depense_id',
        'bon_numero', 'bon_destinataire', 'bon_emis_le',
    ];

    protected $casts = [
        'date_debut'      => 'date:Y-m-d',
        'date_fin'        => 'date:Y-m-d',
        'option_jusqu_au' => 'date:Y-m-d',
        'bon_emis_le'     => 'datetime',
    ];

    public function depart(): BelongsTo
    {
        return $this->belongsTo(VoyageDepart::class, 'depart_id')->withTrashed();
    }

    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Inscription::class);
    }

    public function depense(): BelongsTo
    {
        return $this->belongsTo(Depense::class);
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class);
    }

    /** Sans celles d'une inscription annulée : elles ne sont plus à réserver. */
    public function scopeActives(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereNull($this->qualifyColumn('inscription_id'))
            ->orWhereHas('inscription', fn ($i) => $i->where('statut', '!=', Inscription::ANNULEE)));
    }

    protected static function activityLabel($model): string
    {
        return (string) $model->libelle;
    }
}
