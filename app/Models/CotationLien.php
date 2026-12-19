<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Lien secret qui ouvre une proposition dans le navigateur du client (sans compte).
 * Même principe que LienSuivi : 43 caractères aléatoires, seule l'empreinte sert à la
 * recherche, la valeur est chiffrée pour que l'agence puisse recopier le lien.
 */
class CotationLien extends Model
{
    use BelongsToAgency, GardeLeCreateur;

    /** Sans date de voyage, le lien s'arrête tant de jours après sa création. */
    private const JOURS_SANS_DATE = 180;

    protected $table = 'cotation_liens';

    protected $fillable = ['agency_id', 'cotation_id', 'token_hash', 'token_chiffre', 'premiere_ouverture', 'derniere_ouverture', 'ouvertures'];

    protected $hidden = ['token_hash', 'token_chiffre'];

    protected $casts = ['premiere_ouverture' => 'datetime', 'derniere_ouverture' => 'datetime', 'ouvertures' => 'integer'];

    public function cotation(): BelongsTo
    {
        return $this->belongsTo(Cotation::class);
    }

    /** Le lien de la cotation ; `$nouveau` remplace l'ancien, qui ne s'ouvre plus. */
    public static function pour(Cotation $c, bool $nouveau = false): self
    {
        $lien = self::firstOrNew(['cotation_id' => $c->id], ['agency_id' => $c->agency_id]);
        if (! $lien->exists || $nouveau) {
            $token = Str::random(43);
            $lien->forceFill([
                'agency_id' => $c->agency_id, 'token_hash' => LienSuivi::empreinte($token), 'token_chiffre' => Crypt::encryptString($token),
                'premiere_ouverture' => null, 'derniere_ouverture' => null, 'ouvertures' => 0, 'created_at' => now(),
            ])->save();
        }

        return $lien;
    }

    public function url(): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/proposition/' . Crypt::decryptString($this->token_chiffre);
    }

    /** Ouvert jusqu'à un mois après le voyage ; sans date, 180 jours après la création du lien. */
    public function expireLe(): Carbon
    {
        $fin = $this->cotation?->date_fin ?? $this->cotation?->date_debut;
        $creation = $this->created_at ?? now();

        return $fin
            ? $fin->copy()->addMonthNoOverflow()->endOfDay()->max($creation->copy()->addDays(30)->endOfDay())
            : $creation->copy()->addDays(self::JOURS_SANS_DATE)->endOfDay();
    }

    /** Ce que l'agence voit du lien. */
    public function presenter(): array
    {
        return [
            'url' => $this->url(), 'ouvertures' => $this->ouvertures,
            'premiere_ouverture' => $this->premiere_ouverture?->toIso8601String(),
            'derniere_ouverture' => $this->derniere_ouverture?->toIso8601String(),
            'expire_le' => $this->expireLe()->toDateString(),
        ];
    }
}
