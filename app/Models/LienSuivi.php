<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Lien secret qui ouvre le suivi d'une réservation, d'une demande de visa ou d'un
 * dossier client entier (tous ses achats, sa facture et ses échéances).
 * Le secret fait 43 caractères aléatoires ; seule son empreinte sert à la
 * recherche, sa valeur est chiffrée pour que l'agence puisse recopier le lien.
 */
class LienSuivi extends Model
{
    use BelongsToAgency;

    protected $table = 'liens_suivi';

    protected $fillable = [
        'agency_id', 'reservation_id', 'demande_visa_id', 'dossier_id', 'token_hash', 'token_chiffre', 'created_by',
        'envoye_le', 'envoye_par_canal', 'premiere_ouverture', 'derniere_ouverture', 'ouvertures', 'desactive_le',
    ];

    protected $hidden = ['token_hash', 'token_chiffre'];

    protected $casts = [
        'envoye_le' => 'datetime', 'premiere_ouverture' => 'datetime',
        'derniere_ouverture' => 'datetime', 'desactive_le' => 'datetime', 'ouvertures' => 'integer',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function demandeVisa(): BelongsTo
    {
        return $this->belongsTo(DemandeVisa::class, 'demande_visa_id');
    }

    public function dossierClient(): BelongsTo
    {
        return $this->belongsTo(Dossier::class, 'dossier_id');
    }

    /** La réservation, la demande de visa ou le dossier client suivi. */
    public function dossier(): Reservation|DemandeVisa|Dossier|null
    {
        return $this->reservation_id ? $this->reservation : ($this->demande_visa_id ? $this->demandeVisa : $this->dossierClient);
    }

    /** Colonne qui rattache un élément au dossier. */
    public static function cle(Reservation|DemandeVisa|Dossier $dossier): array
    {
        return [match (true) {
            $dossier instanceof Reservation => 'reservation_id',
            $dossier instanceof DemandeVisa => 'demande_visa_id',
            default                         => 'dossier_id',
        } => $dossier->id];
    }

    public static function actifPour(Reservation|DemandeVisa|Dossier $dossier): ?self
    {
        return self::where(self::cle($dossier))->whereNull('desactive_le')->latest('id')->first();
    }

    public static function creerPour(Reservation|DemandeVisa|Dossier $dossier, ?int $userId): self
    {
        $token = Str::random(43);

        return self::create(self::cle($dossier) + [
            'agency_id'     => $dossier->agency_id,
            'token_hash'    => self::empreinte($token),
            'token_chiffre' => Crypt::encryptString($token),
            'created_by'    => $userId,
        ]);
    }

    public static function empreinte(string $token): string
    {
        return hash('sha256', $token);
    }

    public function token(): string
    {
        return Crypt::decryptString($this->token_chiffre);
    }

    /**
     * Fin de validité : un mois après la fin du voyage, et jamais moins de 30
     * jours après la création du lien (90 jours si le voyage n'a pas de date).
     * Calculée à chaque lecture : elle suit un changement de dates.
     */
    public function expireLe(): Carbon
    {
        $fin = ($d = $this->dossier()) ? self::finVoyage($d) : null;
        $creation = $this->created_at ?? now();

        return $fin
            ? $fin->copy()->addMonthNoOverflow()->endOfDay()->max($creation->copy()->addDays(30)->endOfDay())
            : $creation->copy()->addDays(90)->endOfDay();
    }

    public function utilisable(): bool
    {
        return $this->desactive_le === null && $this->expireLe()->isFuture();
    }

    /** Dernière date connue du voyage, selon le type de dossier. */
    public static function finVoyage(Reservation|DemandeVisa|Dossier $d): ?Carbon
    {
        if ($d instanceof Dossier) {
            // Le dernier voyage du dossier, achats annulés compris (le lien sert encore après)
            return collect()
                ->concat($d->reservations()->with(['flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails', 'evisaDetails'])->get()->map(fn ($r) => self::finVoyage($r)))
                ->concat($d->visas()->get()->map(fn ($v) => self::finVoyage($v)))
                ->concat($d->inscriptions()->with('depart')->get()->map(fn ($i) => $i->depart?->date_retour ?? $i->depart?->date_depart))
                ->filter()->map(fn ($x) => Carbon::parse($x))->max();
        }
        $dates = $d instanceof DemandeVisa
            ? [$d->date_retour, $d->date_voyage]
            : [
                $d->flightDetails?->date_arrivee, $d->flightDetails?->date_depart,
                $d->hotelDetails?->date_depart, $d->hotelDetails?->date_arrivee,
                $d->carDetails?->date_restitution, $d->carDetails?->date_prise,
                $d->assuranceDetails?->date_fin, $d->assuranceDetails?->date_debut,
                $d->evisaDetails?->date_voyage, $d->date_arrivee, $d->date_depart,
            ];

        return collect($dates)->filter()->map(fn ($x) => Carbon::parse($x))->max();
    }
}
