<?php

namespace App\Services;

use App\Mail\AlerteSecuriteMail;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\CookieConnexion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/** Ouvre une connexion (mot de passe, Google, inscription) toujours de la même façon. */
class Connexions
{
    private const APPAREILS_GARDES = 15;

    /**
     * Crée la connexion et complète la réponse : cookie protégé si le site est sur le même
     * domaine que l'API, sinon jeton dans la réponse.
     */
    public static function ouvrir(Request $r, User $u, array $reponse, ?string $via = null, int $statut = 200): JsonResponse
    {
        $nom = self::appareil((string) $r->userAgent());
        $fin = self::fin();
        $jeton = $u->createToken($nom, ['*'], $fin);
        $jeton->accessToken->forceFill(['user_agent' => substr((string) $r->userAgent(), 0, 500), 'ip_address' => $r->ip()])->save();

        $cookies = self::reconnaitre($r, $u, $nom);
        $u->forceFill(['last_login_at' => now()])->save();
        // $u est passé : personne n'est encore reconnu à ce stade de la demande
        ActivityLog::record('login', "Connexion de {$u->prenom} {$u->nom}" . ($via ? " (via {$via})" : ''), null, null, $u);

        return self::remettre($r, $reponse, $jeton->plainTextToken, $fin, $cookies, $statut);
    }

    /** Connexion déjà ouverte avec un jeton gardé dans le navigateur : elle passe dans le cookie. */
    public static function versCookie(Request $r, PersonalAccessToken $jeton): JsonResponse
    {
        if (! CookieConnexion::possible($r)) {
            return response()->json(['cookie' => false]);
        }

        return self::remettre($r, [], (string) $r->bearerToken(), $jeton->expires_at, self::reconnaitre($r, $r->user(), $jeton->name, true));
    }

    /** Remplace la connexion en cours par une neuve. */
    public static function renouveler(Request $r): JsonResponse
    {
        $u = $r->user();
        $ancien = $u->currentAccessToken();
        $fin = self::fin();
        $neuf = $u->createToken($ancien?->name ?? 'API Token', ['*'], $fin);
        $neuf->accessToken->forceFill(['user_agent' => $ancien?->user_agent, 'ip_address' => $r->ip()])->save();
        $ancien?->delete();

        return self::remettre($r, [], $neuf->plainTextToken, $fin);
    }

    private static function remettre(Request $r, array $reponse, string $jeton, ?\DateTimeInterface $fin, array $cookies = [], int $statut = 200): JsonResponse
    {
        $enCookie = CookieConnexion::possible($r);
        $json = response()->json($reponse + ['token' => $enCookie ? null : $jeton, 'cookie' => $enCookie], $statut);
        foreach ($enCookie ? [CookieConnexion::poser($r, $jeton, $fin), ...$cookies] : [] as $c) {
            $json->headers->setCookie($c);
        }

        return $json;
    }

    /** Retient l'appareil ; prévient la personne par e-mail quand il est nouveau pour son compte. */
    private static function reconnaitre(Request $r, User $u, string $nom, bool $sansAlerte = false): array
    {
        $cookies = [];
        $id = CookieConnexion::appareil($r);
        if (! $id && CookieConnexion::possible($r)) {
            $id = Str::random(40);
            $cookies[] = CookieConnexion::poserAppareil($r, $id);
        }
        $cle = $id ? hash('sha256', $id) : 'nom:' . $nom;
        $connus = collect((array) ($u->appareils ?? []));
        $nouveau = ! $connus->contains('id', $cle);
        $premier = $u->appareils === null;
        $u->forceFill(['appareils' => $connus->reject(fn ($a) => ($a['id'] ?? null) === $cle)
            ->push(['id' => $cle, 'nom' => $nom, 'vu' => now()->toDateString()])->take(-self::APPAREILS_GARDES)->values()->all()])->save();

        if ($nouveau && ! $premier && ! $sansAlerte) {
            AlerteSecuriteMail::nouvelAppareil($u, $nom, $r->ip());
        }

        return $cookies;
    }

    /** Une connexion dure au plus `sanctum.expiration` minutes (30 jours par défaut). */
    private static function fin(): ?\DateTimeInterface
    {
        $min = config('sanctum.expiration');

        return $min ? now()->addMinutes((int) $min) : null;
    }

    /** Coupe toutes les connexions d'un compte (désactivation, mot de passe changé par un responsable). */
    public static function couper(User ...$comptes): void
    {
        foreach ($comptes as $u) {
            $u->tokens()->delete();
        }
    }

    /** Nom lisible tiré du navigateur : « Chrome sur Windows ». */
    public static function appareil(string $ua): string
    {
        if ($ua === '') {
            return 'Appareil inconnu';
        }
        $navigateur = match (true) {
            (bool) preg_match('/Edg\//i', $ua) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/i', $ua) => 'Opera',
            (bool) preg_match('/Firefox\//i', $ua) => 'Firefox',
            (bool) preg_match('/Chrome\//i', $ua) => 'Chrome',
            (bool) preg_match('/Safari\//i', $ua) => 'Safari',
            default => 'Navigateur',
        };
        $systeme = match (true) {
            (bool) preg_match('/Windows NT/i', $ua) => 'Windows',
            (bool) preg_match('/iPhone|iPad/i', $ua) => 'iOS',
            (bool) preg_match('/Mac OS X|Macintosh/i', $ua) => 'macOS',
            (bool) preg_match('/Android/i', $ua) => 'Android',
            (bool) preg_match('/Linux/i', $ua) => 'Linux',
            default => 'OS inconnu',
        };

        return "{$navigateur} sur {$systeme}";
    }
}
