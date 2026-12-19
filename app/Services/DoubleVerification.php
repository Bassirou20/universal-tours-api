<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * Double vérification : après le mot de passe, le code à 6 chiffres d'une application
 * (Google Authenticator, Microsoft Authenticator…). Huit codes de secours, utilisables une
 * fois chacun, remplacent le téléphone perdu.
 */
class DoubleVerification
{
    private const MINUTES_POUR_LE_CODE = 10;
    private const NB_CODES = 8;

    public static function active(User $u): bool
    {
        return $u->double_active_le !== null && filled($u->double_secret);
    }

    /** Prépare un secret ; rien n'est demandé à la connexion tant qu'un premier code n'est pas confirmé. */
    public static function preparer(User $u): array
    {
        $g = new Google2FA();
        $secret = $g->generateSecretKey(32);
        $u->forceFill(['double_secret' => $secret, 'double_active_le' => null, 'double_codes' => null, 'double_dernier_pas' => null])->save();
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd())))
            ->writeString($g->getQRCodeUrl('Hironda', $u->email, $secret));

        return ['cle' => trim(chunk_split($secret, 4, ' ')), 'qr' => 'data:image/svg+xml;base64,' . base64_encode($svg)];
    }

    /** Premier code juste : la protection s'active, les codes de secours sont donnés une seule fois. */
    public static function confirmer(User $u, string $code): ?array
    {
        if (blank($u->double_secret) || ! self::codeApplication($u, $code)) {
            return null;
        }
        $u->forceFill(['double_active_le' => now()])->save();

        return self::nouveauxCodes($u);
    }

    public static function nouveauxCodes(User $u): array
    {
        $signes = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes = [];
        while (count($codes) < self::NB_CODES) {
            $c = '';
            for ($i = 0; $i < 10; $i++) {
                $c .= $signes[random_int(0, strlen($signes) - 1)];
            }
            $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
        }
        $u->forceFill(['double_codes' => array_map(self::empreinte(...), $codes)])->save();

        return $codes;
    }

    public static function retirer(User $u): void
    {
        $u->forceFill(['double_secret' => null, 'double_active_le' => null, 'double_codes' => null, 'double_dernier_pas' => null])->save();
    }

    /** Code de l'application, ou code de secours (alors consommé). */
    public static function verifier(User $u, string $code): bool
    {
        $code = trim($code);

        return preg_match('/^\d{3}\s?\d{3}$/', $code) ? self::codeApplication($u, $code) : self::codeDeSecours($u, $code);
    }

    private static function codeApplication(User $u, string $code): bool
    {
        $pas = (new Google2FA())->verifyKeyNewer((string) $u->double_secret, preg_replace('/\D/', '', $code), $u->double_dernier_pas ?? 0, 1);
        if (! is_int($pas)) {
            return false;
        }
        // Un code ne sert qu'une fois, même si deux demandes arrivent ensemble
        $neuf = User::whereKey($u->id)->where(fn ($q) => $q->whereNull('double_dernier_pas')->orWhere('double_dernier_pas', '<', $pas))
            ->toBase()->update(['double_dernier_pas' => $pas]);
        $u->refresh();

        return $neuf === 1;
    }

    private static function codeDeSecours(User $u, string $code): bool
    {
        return DB::transaction(function () use ($u, $code) {
            $verrou = User::whereKey($u->id)->lockForUpdate()->first();
            $codes = (array) ($verrou?->double_codes ?? []);
            $i = array_search(self::empreinte($code), $codes, true);
            if ($i === false) {
                return false;
            }
            unset($codes[$i]);
            $verrou->forceFill(['double_codes' => array_values($codes)])->save();
            $u->refresh();

            return true;
        });
    }

    private static function empreinte(string $code): string
    {
        return hash('sha256', preg_replace('/[^a-z0-9]/', '', mb_strtolower($code)));
    }

    // ── Entre le mot de passe et le code ────────────────────────────────────

    /** Preuve, valable 10 minutes, que le mot de passe vient d'être accepté. Elle n'ouvre rien à elle seule. */
    public static function defi(User $u, ?string $via = null): string
    {
        return Crypt::encryptString(json_encode(['usage' => 'double', 'id' => $u->id, 'via' => $via,
            'fin' => now()->addMinutes(self::MINUTES_POUR_LE_CODE)->getTimestamp(), 'mdp' => sha1((string) $u->password)]));
    }

    /** @return array{0: User, 1: string|null}|null */
    public static function lireDefi(string $defi): ?array
    {
        try {
            $d = json_decode(Crypt::decryptString($defi), true);
        } catch (DecryptException) {
            return null;
        }
        if (! is_array($d) || ($d['usage'] ?? null) !== 'double' || ($d['fin'] ?? 0) < now()->getTimestamp()) {
            return null;
        }
        $u = User::find($d['id'] ?? 0);

        return $u && $u->actif && self::active($u) && hash_equals(sha1((string) $u->password), (string) ($d['mdp'] ?? '')) ? [$u, $d['via'] ?? null] : null;
    }
}
