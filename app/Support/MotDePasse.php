<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Mots de passe : provisoires difficiles à deviner, et confirmation avant une action sensible. */
class MotDePasse
{
    public const MESSAGES = [
        'confirmed' => 'Les deux mots de passe ne sont pas les mêmes.',
        'password.min' => 'Le mot de passe doit faire au moins 8 caractères.',
        'min' => 'Le mot de passe doit faire au moins 8 caractères.',
        'password.letters' => 'Ajoutez au moins une lettre au mot de passe.',
        'password.numbers' => 'Ajoutez au moins un chiffre au mot de passe.',
        'password.uncompromised' => 'Ce mot de passe figure dans des listes de mots de passe volés : choisissez-en un autre.',
    ];

    /** Facile à dicter (ni 0/O, ni 1/l/i) et impossible à deviner : « kmpr-7t3x-w9hb ». */
    public static function provisoire(): string
    {
        $signes = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $s = '';
            for ($i = 0; $i < 12; $i++) {
                $s .= $signes[random_int(0, strlen($signes) - 1)];
            }
        } while (! preg_match('/[a-z]/', $s) || ! preg_match('/\d/', $s));

        return implode('-', str_split($s, 4));
    }

    /**
     * Le mot de passe actuel est demandé avant de changer l'email ou la double vérification :
     * une session laissée ouverte ne suffit pas pour prendre le compte.
     */
    public static function confirmer(User $u, ?string $saisi, string $champ = 'current_password'): void
    {
        $refus = fn (int $code, string $message) => throw new HttpResponseException(response()->json([
            'code' => 'mot_de_passe_requis', 'message' => $message, 'errors' => [$champ => [$message]],
        ], $code));

        if (blank($saisi)) {
            $refus(422, 'Indiquez votre mot de passe actuel pour confirmer.');
        }
        $cle = 'confirmation:' . $u->id;
        if (RateLimiter::tooManyAttempts($cle, 5)) {
            $refus(429, "Trop d'essais. Réessayez dans " . max(1, (int) ceil(RateLimiter::availableIn($cle) / 60)) . ' minute(s).');
        }
        if (! Hash::check((string) $saisi, (string) $u->password)) {
            RateLimiter::hit($cle, 15 * 60);
            $refus(422, 'Le mot de passe actuel est incorrect.' . ($u->google_id ? ' Vous vous connectez avec Google ? Créez un mot de passe avec « Mot de passe oublié ».' : ''));
        }
        RateLimiter::clear($cle);
    }
}
