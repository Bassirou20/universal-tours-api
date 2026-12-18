<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Paiement extends Model
{
    use HasFactory, LogsActivity, BelongsToAgency, GardeLeCreateur;

    /** Qui a enregistré le paiement (rempli tout seul par GardeLeCreateur). */
    public const COLONNE_CREATEUR = 'user_id';

    /**
     * Mode de paiement spécial : règlement par imputation sur l'avoir (crédit
     * prépayé) du client. Un paiement de ce mode crée AUTOMATIQUEMENT une ligne
     * ClientAvoir(utilisation) miroir (voir App\Services\AvoirService) afin que
     * la caisse et le portefeuille d'avoirs restent cohérents.
     */
    public const MODE_AVOIR = 'avoir';

    /**
     * Modes de paiement autorisés — DOIT rester aligné sur l'ENUM SQL de la
     * colonne `paiements.mode_paiement`. Sert à valider les requêtes (in:...)
     * pour éviter un 500 « Data truncated » quand un mode inconnu atteint la BD.
     */
    public const MODES = [
        'especes',
        'carte',
        'virement',
        'wave',
        'orange_money',
        'free_money',
        'cheque',
        self::MODE_AVOIR,
    ];

   protected $fillable = [
    'agency_id',
    'facture_id',
    'lot',
    'versement', // même versement réglé en plusieurs modes
    'user_id',
    'montant',
    'mode_paiement',
    'reference',
    'transaction_id', // seulement si colonne existe
    'date_paiement',
    'statut',
    'notes',
    'motif_annulation',
    'annule_le',
    'annule_par',
];

    protected $casts = [
        'date_paiement' => 'date',
        'montant' => 'decimal:2',
        'annule_le' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function facture()
    {
        return $this->belongsTo(Facture::class);
    }
}
