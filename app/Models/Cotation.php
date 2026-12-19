<?php

namespace App\Models;

use App\Services\CotationCalculator;
use App\Services\TachesAuto;
use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * Cotation d'un voyage : coûts, gain de l'agence et prix proposé au client.
 */
class Cotation extends Model
{
    use BelongsToAgency, SoftDeletes, LogsActivity, GardeLeCreateur;

    protected $hidden = ['is_modele', 'photo_path'];

    protected $appends = ['a_photo'];

    /** Jours sans réponse après l'envoi avant de relancer le client (page Rappels). */
    public const JOURS_RELANCE = 3;

    public const STATUTS = ['brouillon', 'envoyee', 'acceptee', 'refusee', 'expiree'];

    protected $fillable = [
        'agency_id', 'client_id', 'reservation_id', 'inscription_id', 'reference',
        'titre', 'destination', 'date_debut', 'date_fin',
        'pax_payants', 'enfants', 'individuelles', 'gratuites', 'gain_mode', 'gain_montant', 'prix_impose', 'taux_eur', 'marge_pct', 'commission_pct',
        'frais_dossier', 'imprevus', 'arrondi',
        'valide_jusqu_au', 'statut', 'inclus', 'programme', 'conditions', 'notes',
        'formules', 'formule_choisie', 'prix_par_pax', 'prix_total',
    ];

    protected $casts = [
        'gain_montant'    => 'float',
        'prix_impose'     => 'float',
        'date_debut'      => 'date:Y-m-d',
        'date_fin'        => 'date:Y-m-d',
        'valide_jusqu_au' => 'date:Y-m-d',
        'pax_payants'     => 'integer',
        'gratuites'       => 'integer',
        'enfants'         => 'integer',
        'individuelles'   => 'integer',
        'formules'        => 'array',
        'programme'       => 'array',
        'envoyee_le'      => 'datetime',
        'taux_eur'        => 'float',
        'marge_pct'       => 'float',
        'commission_pct'  => 'float',
        'frais_dossier'   => 'float',
        'imprevus'        => 'float',
        'arrondi'         => 'integer',
        'prix_par_pax'    => 'float',
        'prix_total'      => 'float',
    ];

    protected static function booted(): void
    {
        // Date d'envoi au client : point de départ des relances
        static::saving(function (Cotation $c) {
            if ($c->isDirty('statut')) {
                if ($c->statut === 'envoyee') {
                    $c->envoyee_le = now();
                } elseif ($c->statut === 'brouillon') {
                    $c->envoyee_le = null;
                }
            }
        });
        // Relancer, créer l'inscription… : les tâches suivent la vie de la cotation
        static::saved(function (Cotation $c) {
            if ($c->wasRecentlyCreated || $c->wasChanged(['statut', 'envoyee_le', 'client_id', 'titre', 'inscription_id'])) {
                TachesAuto::cotation($c);
            }
        });
        static::deleted(fn (Cotation $c) => TachesAuto::cotation($c));
    }

    /** Formules proposées : au moins deux, sinon la cotation n'a qu'un prix. */
    public function formulesActives(): array
    {
        $f = array_values(array_filter((array) ($this->formules ?? []), fn ($x) => is_array($x) && filled($x['cle'] ?? null)));

        return count($f) >= 2 ? $f : [];
    }

    public function getAPhotoAttribute(): bool
    {
        return (bool) $this->photo_path;
    }

    /** Photo de couverture de la proposition, rangée hors du dossier public. */
    public function photoFilePath(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }
        $disque = Storage::disk('local');

        return $disque->exists($this->photo_path) ? $disque->path($this->photo_path) : null;
    }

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

    /** Lien de la page ouverte par le client. */
    public function lien(): HasOne
    {
        return $this->hasOne(CotationLien::class);
    }

    /** Accord et questions du client, les plus récents d'abord. */
    public function reponses(): HasMany
    {
        return $this->hasMany(CotationReponse::class)->orderByDesc('id');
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
