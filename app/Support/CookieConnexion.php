<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Quand le site et l'API sont sur le même domaine (hironda.com et api.hironda.com), la
 * connexion tient dans un cookie que le JavaScript de la page ne peut pas lire : un script
 * malveillant ne peut pas l'emporter. Ailleurs (ancienne adresse, outils), le jeton habituel.
 *
 * Le cookie ne compte qu'avec l'en-tête X-Hironda, qu'un autre site ne peut pas envoyer sans
 * l'accord de l'API (CORS) : une page piégée ne peut pas agir à la place de la personne.
 */
class CookieConnexion
{
    public const ENTETE = 'X-Hironda';

    public static function possible(Request $r): bool
    {
        return $r->headers->get(self::ENTETE) === '1' && self::memeSite($r, (string) $r->headers->get('Origin'));
    }

    /** Le jeton porté par le cookie, si cette demande a le droit de s'en servir. */
    public static function jeton(Request $r): ?string
    {
        if ($r->headers->get(self::ENTETE) !== '1') {
            return null;
        }
        $origine = (string) $r->headers->get('Origin');
        if ($origine !== '' && ! self::memeSite($r, $origine)) {
            return null;
        }
        $v = $r->cookies->get(self::nom($r));

        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function poser(Request $r, string $jeton, ?\DateTimeInterface $fin): Cookie
    {
        return self::cookie($r, self::nom($r), $jeton, $fin ?? now()->addDays(30));
    }

    public static function retirer(Request $r): Cookie
    {
        return self::cookie($r, self::nom($r), '', now()->subYear());
    }

    // ── Appareil connu (pour prévenir d'une connexion depuis un nouvel appareil) ──

    public static function appareil(Request $r): ?string
    {
        $v = self::possible($r) ? $r->cookies->get(self::nom($r) . '-appareil') : null;

        return is_string($v) && preg_match('/^[A-Za-z0-9]{40}$/', $v) ? $v : null;
    }

    public static function poserAppareil(Request $r, string $id): Cookie
    {
        return self::cookie($r, self::nom($r) . '-appareil', $id, now()->addYear());
    }

    private static function cookie(Request $r, string $nom, string $valeur, \DateTimeInterface $fin): Cookie
    {
        return new Cookie($nom, $valeur, $fin, '/', null, $r->isSecure(), true, false, Cookie::SAMESITE_STRICT);
    }

    /** « __Host- » : le navigateur refuse ce cookie s'il n'est pas en https et propre à cette adresse. */
    private static function nom(Request $r): string
    {
        return ($r->isSecure() ? '__Host-' : '') . 'hironda';
    }

    /** Même adresse, ou API dans un sous-domaine du site, avec le même protocole. */
    private static function memeSite(Request $r, string $origine): bool
    {
        $o = parse_url($origine);
        $site = strtolower((string) ($o['host'] ?? ''));
        $api = strtolower($r->getHost());

        return $site !== '' && ($o['scheme'] ?? '') === $r->getScheme()
            && ($site === $api || (str_contains($site, '.') && str_ends_with($api, '.' . $site)));
    }
}
