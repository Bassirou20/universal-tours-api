<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Facture extends Model
{
    use HasFactory, LogsActivity, BelongsToAgency, GardeLeCreateur;

    public const DOSSIER = 'dossier';
    public const PENALITE = 'penalite';
    /** Facture unique d'un dossier : ses lignes sont les factures des achats (voir App\Services\FactureDossier). */
    public const GROUPE = 'groupe';

    /** Comme la colonne : une facture d'achat, sauf indication contraire. */
    protected $attributes = ['nature' => self::DOSSIER];

    protected $fillable = [
        'agency_id',
        'reservation_id',
        'demande_visa_id',
        'inscription_id',
        'dossier_id',
        'groupe_id',
        'numero',
        'date_facture',
        'due_date',
        'montant_sous_total',
        'montant_taxes',
        'montant_total',
        'tva_taux',
        'montant_tva',
        'statut',
        'nature',
        'motif_annulation',
        'annulee_le',
        'annulee_par',
        'pdf_path',
    ];


    protected $casts = [
    'date_facture' => 'date',
    'due_date' => 'date:Y-m-d',
    'annulee_le' => 'datetime',
    'montant_sous_total' => 'decimal:2',
    'montant_taxes' => 'decimal:2',
    'montant_total' => 'decimal:2',
    'tva_taux' => 'float',
    'montant_tva' => 'decimal:2',
    ];
    /** Facture d'une demande de visa (sans réservation). */
    public function demandeVisa()
    {
        return $this->belongsTo(DemandeVisa::class, 'demande_visa_id');
    }

    /** Facture d'une inscription à un voyage (sans réservation). */
    public function inscription()
    {
        return $this->belongsTo(Inscription::class);
    }

    /** Client payeur : celui de la réservation, de la demande de visa, de l'inscription ou du dossier. */
    public function clientId(): ?int
    {
        return $this->reservation?->client_id ?? $this->demandeVisa?->client_id ?? $this->inscription?->client_id ?? $this->dossier?->client_id;
    }

    /** Le client lui-même (supprimé compris). */
    public function clientPayeur(): ?Client
    {
        return $this->reservation?->client ?? $this->demandeVisa?->client ?? $this->inscription?->client ?? $this->dossier?->client;
    }

    public function estGroupe(): bool
    {
        return $this->nature === self::GROUPE;
    }

    /** Dossier de la facture unique (nature « groupe »). */
    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    /** Facture du dossier dans laquelle cette facture d'achat est regroupée. */
    public function groupe()
    {
        return $this->belongsTo(Facture::class, 'groupe_id');
    }

    /** Factures des achats regroupées dans cette facture de dossier. */
    public function lignes()
    {
        return $this->hasMany(Facture::class, 'groupe_id');
    }

    public function echeances()
    {
        return $this->hasMany(FactureEcheance::class)->orderBy('position');
    }

    protected static function booted(): void
    {
        // La facture du dossier suit ses lignes ; un nouvel achat du dossier la rejoint
        static::saved(fn (Facture $f) => \App\Services\FactureDossier::apresEnregistrement($f));
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    public function paiements()
    {
        return $this->hasMany(Paiement::class);
    }

    /**
     * Génère un numéro de facture unique au format :
     *   {AGENCY_PREFIX}-FAC-{YYMMDD}-{NNN}
     * Ex: UTA-FAC-260527-001 (Universal Tours), SHV-FAC-260527-001 (Sahara)
     *
     * La séquence NNN est isolée par agence ET par jour grâce au Global Scope
     * appliqué automatiquement sur ce modèle (via BelongsToAgency).
     *
     * @param  int|null  $agencyId  Force l'agence (optionnel, fallback sur tenant courant)
     */
    public static function generateNumero(?int $agencyId = null): string
    {
        $agencyId = $agencyId ?? tenant_id();

        // Préfixe agence — fallback "UT" si pas de contexte (CLI, super_admin)
        $agency       = $agencyId ? \App\Models\Agency::find($agencyId) : null;
        $agencyPrefix = $agency?->ref_prefix ?? 'UT';

        $dateShort = now()->format('ymd');
        $prefix    = "{$agencyPrefix}-FAC-{$dateShort}-";

        // Récupère le dernier numéro du jour pour cette agence
        // Le Global Scope ajoute déjà WHERE agency_id = X, donc séquence isolée.
        // Un compteur par préfixe, verrouillé jusqu'à la fin de l'écriture : deux factures
        // créées en même temps se suivent, sans se bloquer ni prendre le même numéro.
        $dernier = static::query()->where('numero', 'like', $prefix . '%')->orderByRaw('length(numero) desc')->orderByDesc('numero')->value('numero');
        $depart = $dernier && preg_match('/-(\d{3,})$/', $dernier, $m) ? (int) $m[1] + 1 : 1;
        do {
            \Illuminate\Support\Facades\DB::statement(
                'insert into facture_compteurs (prefixe, dernier) values (?, ?) on duplicate key update dernier = greatest(dernier + 1, values(dernier))',
                [$prefix, $depart]
            );
            $next = (int) \Illuminate\Support\Facades\DB::table('facture_compteurs')->where('prefixe', $prefix)->lockForUpdate()->value('dernier');
            $numero = $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
        } while (static::query()->where('numero', $numero)->exists());

        return $numero;
    }
}
