<?php

namespace App\Models;

use App\Services\CotationCalculator;
use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Cotation d'un voyage : coûts, gain de l'agence et prix proposé au client.
 */
class Cotation extends Model
{
    use BelongsToAgency, SoftDeletes, LogsActivity, GardeLeCreateur;

    protected $hidden = ['is_modele'];

    public const STATUTS = ['brouillon', 'envoyee', 'acceptee', 'refusee', 'expiree'];

    protected $fillable = [
        'agency_id', 'client_id', 'reservation_id', 'inscription_id', 'reference',
        'titre', 'destination', 'date_debut', 'date_fin',
        'pax_payants', 'gratuites', 'gain_mode', 'gain_montant', 'prix_impose', 'taux_eur', 'marge_pct', 'commission_pct',
        'frais_dossier', 'imprevus', 'arrondi',
        'valide_jusqu_au', 'statut', 'inclus', 'conditions', 'notes',
        'prix_par_pax', 'prix_total',
    ];

    protected $casts = [
        'gain_montant'    => 'float',
        'prix_impose'     => 'float',
        'date_debut'      => 'date:Y-m-d',
        'date_fin'        => 'date:Y-m-d',
        'valide_jusqu_au' => 'date:Y-m-d',
        'pax_payants'     => 'integer',
        'gratuites'       => 'integer',
        'taux_eur'        => 'float',
        'marge_pct'       => 'float',
        'commission_pct'  => 'float',
        'frais_dossier'   => 'float',
        'imprevus'        => 'float',
        'arrondi'         => 'integer',
        'prix_par_pax'    => 'float',
        'prix_total'      => 'float',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** Inscription créée quand le client a accepté. */
    public function inscription(): BelongsTo
    {
        return $this->belongsTo(Inscription::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(CotationLigne::class)->orderBy('position')->orderBy('id');
    }

    /** Calcul complet (coûts, marge, prix, simulation) à partir des lignes. */
    public function calcul(): array
    {
        return CotationCalculator::compute($this->toArray(), $this->lignes->toArray());
    }

    /** Met à jour les prix conservés en base (affichage des listes). */
    public function refreshPrix(): void
    {
        $this->loadMissing('lignes');
        $c = $this->calcul();
        $this->forceFill([
            'prix_par_pax' => $c['prix_par_pax'],
            'prix_total'   => $c['prix_total'],
        ])->saveQuietly();
    }
}
