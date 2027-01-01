<?php

namespace App\Models;

use App\Support\Tenant;
use App\Support\Tva;
use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Reservation extends Model
{
    use HasFactory, SoftDeletes, LogsActivity, BelongsToAgency, GardeLeCreateur;

    public const TYPE_BILLET_AVION = 'billet_avion';
    public const TYPE_EVENEMENT    = 'evenement';
    public const TYPE_HOTEL        = 'hotel';
    public const TYPE_VOITURE      = 'voiture';
    public const TYPE_ASSURANCE    = 'assurance';
    public const TYPE_FORFAIT      = 'forfait';
    public const TYPE_EVISA        = 'evisa';

    public const STATUT_EN_ATTENTE = 'en_attente';
    public const STATUT_CONFIRME   = 'confirmee';
    public const STATUT_ANNULE     = 'annulee';

    public const TYPES = [
        self::TYPE_BILLET_AVION,
        self::TYPE_EVENEMENT,
        self::TYPE_HOTEL,
        self::TYPE_VOITURE,
        self::TYPE_FORFAIT,
        self::TYPE_ASSURANCE,
        self::TYPE_EVISA,
    ];

    protected $fillable = [
        'agency_id',
        'client_id',

        // Général
        'type',
        'produit_id',
        'forfait_id',
        'reference',
        'statut',
        'nombre_personnes',
        'passenger_id',

        // Montants
        'montant_sous_total',
        'montant_taxes',
        'montant_total',
        // Taux figé à la création (vide = sans TVA) ; la TVA elle-même est calculée ici
        'tva_taux',
        // Fournisseur de l'achat (billet, assurance) : interne, jamais montré au client
        'fournisseur_id',
        'fournisseur_nom',

        // Billet avion (champs racine — conservés pour compatibilité)
        'ville_depart',
        'ville_arrivee',
        'date_depart',
        'date_arrivee',
        'compagnie',

        'notes',

        // CORRECTION : import_hash et import_source ajoutés
        // Nécessaires pour la déduplication dans ImportReservationsJanvier
        // → créer la migration si les colonnes n'existent pas encore :
        //   php artisan make:migration add_import_hash_to_reservations_table
        'import_hash',
        'import_source',
        'import_paiement',
    ];

    protected $casts = [
        'montant_sous_total' => 'decimal:2',
        'montant_taxes'      => 'decimal:2',
        'montant_total'      => 'decimal:2',
        'tva_taux'           => 'float',
        'montant_tva'        => 'decimal:2',
        'date_depart'        => 'date',
        'date_arrivee'       => 'date',
        'achat_confirme_le'  => 'datetime',
    ];

    /** Vrai pendant que l'on complète son prix d'achat : le prix du client ne bouge pas (App\Services\PrixAchat). */
    public bool $prixConserve = false;

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            self::TYPE_BILLET_AVION => "Billet d'avion",
            self::TYPE_EVENEMENT    => "Événement",
            self::TYPE_HOTEL        => "Hôtel",
            self::TYPE_VOITURE      => "Location de voiture",
            self::TYPE_FORFAIT      => "Forfait",
            self::TYPE_ASSURANCE    => "Assurance",
            self::TYPE_EVISA        => "E-Visa / Assistance visa",
            default                 => "Inconnu",
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Client::class);
    }

    protected static function booted()
    {
        // TVA de l'agence : son taux est figé à la création, puis le prix suit les frais
        static::saving(function (Reservation $r) {
            if (! $r->exists && $r->tva_taux === null) {
                $r->tva_taux = Tva::tauxAgence($r->agency_id ?: Tenant::id());
            }
            $r->appliquerTva();
            // Nouveau prix sans aucun frais : le prix d'achat confirmé avant ne vaut plus
            if ($r->exists && ! $r->prixConserve && $r->achat_confirme_le && (float) $r->montant_taxes <= 0
                && $r->isDirty(['montant_total', 'montant_sous_total', 'montant_taxes'])) {
                $r->achat_confirme_le = null;
            }
        });

        // Fallback : génère une référence si aucune n'a été définie à la création.
        // Inclut le préfixe de l'agence pour rester cohérent en multi-tenancy.
        static::created(function (Reservation $r) {
            if (!empty($r->reference)) return;

            $agency       = \App\Models\Agency::find($r->agency_id);
            $agencyPrefix = $agency?->ref_prefix ?? 'UT';
            $date         = ($r->created_at ?? now())->format('Ymd');

            $r->reference = "{$agencyPrefix}-RES-{$date}-" . str_pad((string)$r->id, 4, '0', STR_PAD_LEFT);
            $r->saveQuietly();
        });
    }

    /**
     * Le prix envoyé est hors taxe (achat + frais) ; la TVA porte sur les frais et s'y ajoute.
     * Sans nouveau prix, le hors-taxe se recompose de l'achat et des frais.
     */
    public function appliquerTva(): void
    {
        $taux = (float) ($this->tva_taux ?? 0);
        if ($this->prixConserve || $taux <= 0 || ($this->exists && ! $this->isDirty(['montant_total', 'montant_sous_total', 'montant_taxes', 'tva_taux']))) {
            return;
        }
        $frais = (float) $this->montant_taxes;
        $ht = ! $this->exists || $this->isDirty('montant_total')
            ? (float) $this->montant_total
            : (float) $this->montant_sous_total + $frais;
        // Mêmes frais et même hors-taxe qu'avant : rien n'a changé, la TVA arrondie au franc non plus
        if ($this->exists && ! $this->isDirty('tva_taux') && abs($frais - (float) $this->getOriginal('montant_taxes')) < 0.01
            && abs($ht - (float) $this->getOriginal('montant_total') + (float) $this->getOriginal('montant_tva')) < 0.01) {
            $this->montant_sous_total = $this->getOriginal('montant_sous_total');
            $this->montant_tva = $this->getOriginal('montant_tva');
            $this->montant_total = $this->getOriginal('montant_total');

            return;
        }
        $this->montant_sous_total = round(max(0, $ht - $frais), 2);
        $this->montant_tva = Tva::sur($frais, $taux);
        $this->montant_total = round($ht + (float) $this->montant_tva, 2);
    }

    /* Helpers */
    public function isBilletAvion(): bool { return $this->type === self::TYPE_BILLET_AVION; }
    public function isEvenement(): bool   { return $this->type === self::TYPE_EVENEMENT; }
    public function isHotel(): bool       { return $this->type === self::TYPE_HOTEL; }
    public function isVoiture(): bool     { return $this->type === self::TYPE_VOITURE; }
    public function isEvisa(): bool       { return $this->type === self::TYPE_EVISA; }

    /* Relations */
    public function produit(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Produit::class);
    }

    public function flightDetails(): HasOne
    {
        return $this->hasOne(\App\Models\ReservationFlightDetail::class);
    }

    public function assuranceDetails(): HasOne
    {
        return $this->hasOne(\App\Models\ReservationAssurance::class);
    }

    public function evisaDetails(): HasOne
    {
        return $this->hasOne(\App\Models\ReservationEvisaDetail::class);
    }

    public function hotelDetails(): HasOne
    {
        return $this->hasOne(\App\Models\ReservationHotelDetail::class);
    }

    public function carDetails(): HasOne
    {
        return $this->hasOne(\App\Models\ReservationCarDetail::class);
    }

    public function forfait(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Forfait::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(\App\Models\Participant::class);
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Participant::class, 'passenger_id');
    }

    /** Dossier du client qui regroupe cet élément avec d'autres (facultatif). */
    public function dossier(): BelongsTo
    {
        return $this->belongsTo(Dossier::class);
    }

    public function factures(): HasMany
    {
        return $this->hasMany(\App\Models\Facture::class);
    }

    public function penalites(): HasMany
    {
        return $this->hasMany(\App\Models\ReservationPenalite::class)->orderByDesc('imposed_at');
    }

    public function passengers(): HasMany
    {
        return $this->participants()->where('role', 'passenger');
    }
}