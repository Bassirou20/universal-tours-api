<?php

namespace App\Models;

use App\Services\TachesAuto;
use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Inscription d'un client à un départ. Ses règles sont dans InscriptionService. */
class Inscription extends Model
{
    use BelongsToAgency, LogsActivity, GardeLeCreateur;

    public const INSCRIT = 'inscrit';
    public const ATTENTE = 'attente';
    public const ANNULEE = 'annulee';
    public const STATUTS = [self::INSCRIT, self::ATTENTE, self::ANNULEE];

    /** Encaissé net d'une inscription (sous-requête). */
    public const SQL_PAYE = "(select coalesce(sum(p.montant), 0) from paiements p inner join factures f on f.id = p.facture_id
        where f.inscription_id = inscriptions.id and p.statut = 'recu')";

    protected $fillable = [
        'agency_id', 'depart_id', 'client_id', 'reference', 'cle', 'statut', 'nb_places', 'remise', 'montant_total',
        'montant_du', 'penalite', 'notes', 'place_gardee_jusqu_au', 'alerte_place_le', 'annulee_le', 'motif_annulation', 'created_by',
    ];

    protected $hidden = ['cle'];

    protected $casts = [
        'nb_places'             => 'integer',
        'remise'                => 'float',
        'montant_total'         => 'float',
        'montant_du'            => 'float',
        'penalite'              => 'float',
        'place_gardee_jusqu_au' => 'datetime',
        'alerte_place_le'       => 'datetime',
        'annulee_le'            => 'datetime',
    ];

    public function depart(): BelongsTo
    {
        return $this->belongsTo(VoyageDepart::class, 'depart_id')->withTrashed();
    }

    protected static function booted(): void
    {
        // Les carnets à envoyer et les nouvelles à prendre suivent les inscrits du départ
        static::saved(function (Inscription $i) {
            if (! $i->wasRecentlyCreated && ! $i->wasChanged(['statut', 'depart_id', 'client_id'])) {
                return;
            }
            foreach (array_unique(array_filter([$i->depart_id, $i->getOriginal('depart_id')])) as $id) {
                TachesAuto::depart(VoyageDepart::find($id));
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(InscriptionLigne::class)->orderBy('id');
    }

    public function voyageurs(): HasMany
    {
        return $this->hasMany(InscriptionVoyageur::class)->orderBy('position')->orderBy('id');
    }

    /** Dossier du client qui regroupe cet élément avec d'autres (facultatif). */
    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }

    public function factures(): HasMany
    {
        return $this->hasMany(Facture::class);
    }

    /** « Excursion Saloum, 12/12/2026 » */
    public function intitule(): string
    {
        $d = $this->depart;

        return trim(($d?->voyage?->nom ?? 'Voyage') . ($d?->date_depart ? ', ' . $d->date_depart->format('d/m/Y') : ''));
    }
}
