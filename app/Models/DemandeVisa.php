<?php

namespace App\Models;

use App\Support\Tenant;
use App\Support\Tva;
use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Demande de visa : entité à part entière (dossier + demandeurs + pièces + facture).
 */
class DemandeVisa extends Model
{
    use BelongsToAgency, SoftDeletes, LogsActivity, GardeLeCreateur;

    protected $table = 'demandes_visa';

    public const STATUT_CONSTITUTION  = 'constitution';   // pièces en cours de collecte
    public const STATUT_DEPOSE        = 'depose';         // déposé au consulat / en ligne
    public const STATUT_EN_TRAITEMENT = 'en_traitement';  // en cours d'instruction
    public const STATUT_DECIDE        = 'decide';         // décisions rendues (voir chaque demandeur)
    public const STATUT_RESTITUE      = 'restitue';       // passeports / visas remis au client
    public const STATUT_ANNULE        = 'annule';

    public const STATUTS = [
        self::STATUT_CONSTITUTION, self::STATUT_DEPOSE, self::STATUT_EN_TRAITEMENT,
        self::STATUT_DECIDE, self::STATUT_RESTITUE, self::STATUT_ANNULE,
    ];

    public const TYPES_VISA = ['tourisme', 'affaires', 'visite_familiale', 'etudes', 'travail', 'transit', 'religieux', 'medical', 'autre'];

    /** Pièces attendues pour chaque demandeur (checklist d'avancement). */
    public const PIECES_REQUISES = [
        EvisaDocument::TYPE_PASSEPORT,
        EvisaDocument::TYPE_PHOTO_IDENTITE,
        EvisaDocument::TYPE_JUSTIFICATIF_VOYAGE,
        EvisaDocument::TYPE_FORMULAIRE,
    ];

    protected $fillable = [
        'agency_id', 'client_id', 'reference', 'pays_destination', 'type_visa',
        'date_voyage', 'date_retour', 'duree_sejour',
        'statut', 'date_depot', 'date_decision', 'date_restitution',
        'frais_consulaires', 'frais_service', 'montant_total', 'tva_taux', 'montant_tva', 'notes',
        // Fournisseur du visa (centre, prestataire) : interne, jamais montré au client
        'fournisseur_id', 'fournisseur_nom',
    ];

    protected $casts = [
        'date_voyage'       => 'date:Y-m-d',
        'date_retour'       => 'date:Y-m-d',
        'date_depot'        => 'date:Y-m-d',
        'date_decision'     => 'date:Y-m-d',
        'date_restitution'  => 'date:Y-m-d',
        'frais_consulaires' => 'float',
        'frais_service'     => 'float',
        'montant_total'     => 'float',
        'tva_taux'          => 'float',
        'montant_tva'       => 'float',
        'achat_confirme_le' => 'datetime',
    ];

    protected static function booted(): void
    {
        // TVA de l'agence : taux figé à la création de la demande
        static::saving(function (DemandeVisa $d) {
            if (! $d->exists && $d->tva_taux === null) {
                $d->tva_taux = Tva::tauxAgence($d->agency_id ?: Tenant::id());
            }
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function demandeurs(): HasMany
    {
        return $this->hasMany(DemandeVisaDemandeur::class)->orderBy('position')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EvisaDocument::class)->orderBy('type')->orderByDesc('id');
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

    /** (frais consulaires + frais de service) × nombre de demandeurs, plus la TVA sur les frais de service. */
    public function montantCalcule(?int $nbDemandeurs = null): float
    {
        $nb = $nbDemandeurs ?? $this->demandeurs()->count();
        return round(((float) $this->frais_consulaires + (float) $this->frais_service) * max(1, $nb) + $this->montantTva($nb), 2);
    }

    /** TVA de l'agence sur ses frais de service (0 si la demande est sans TVA). */
    public function montantTva(?int $nbDemandeurs = null): float
    {
        $nb = $nbDemandeurs ?? $this->demandeurs()->count();
        return Tva::sur((float) $this->frais_service * max(1, $nb), $this->tva_taux);
    }

    /** Montants de sa facture : un seul montant sans TVA, sinon achat, frais, TVA et total. */
    public function montantsFacture(): array
    {
        $total = (float) $this->montant_total;
        $tva = (float) $this->montant_tva;
        if ($tva <= 0) {
            return ['montant_sous_total' => $total, 'montant_taxes' => 0, 'montant_total' => $total, 'tva_taux' => null, 'montant_tva' => 0];
        }
        $frais = round((float) $this->frais_service * max(1, $this->demandeurs()->count()), 2);

        return ['montant_sous_total' => round(max(0, $total - $tva - $frais), 2), 'montant_taxes' => $frais, 'montant_total' => $total,
            'tva_taux' => $this->tva_taux, 'montant_tva' => $tva];
    }
}
