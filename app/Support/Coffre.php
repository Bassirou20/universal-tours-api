<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Chiffrement des données personnelles : numéros de passeport en base, pièces des
 * clients et sauvegardes sur le disque. Toutes les clés viennent de APP_KEY : sans
 * elle, rien n'est lisible. Elle se garde donc aussi hors du serveur.
 */
class Coffre
{
    /** Début des fichiers chiffrés ; un fichier plus ancien, en clair, n'a pas cette marque. */
    public const MARQUE = "HIRONDA\x01";

    private const BLOC = 1048576;
    private const ALGO = 'aes-256-gcm';

    // ── Valeurs en base ─────────────────────────────────────────────────────

    public static function fermer(?string $valeur): ?string
    {
        return blank($valeur) ? null : Crypt::encryptString($valeur);
    }

    /** Lit une valeur chiffrée, ou une ancienne valeur encore en clair. */
    public static function ouvrir(?string $valeur): ?string
    {
        if (blank($valeur) || ! self::estFermee($valeur)) {
            return $valeur;
        }
        try {
            return Crypt::decryptString($valeur);
        } catch (DecryptException $e) {
            report($e); // clé changée ou valeur abîmée : on ne montre pas la version chiffrée

            return null;
        }
    }

    public static function estFermee(?string $valeur): bool
    {
        if (! is_string($valeur) || ! str_starts_with($valeur, 'eyJ')) {
            return false;
        }
        $d = json_decode((string) base64_decode($valeur, true), true);

        return is_array($d) && isset($d['iv'], $d['value'], $d['mac']);
    }

    /**
     * Empreinte d'un numéro : permet de retrouver « A 123-4567 » en tapant « a1234567 »
     * sans déchiffrer la base. Vide si le texte ne ressemble pas à un numéro de document.
     */
    public static function empreinte(?string $numero): string
    {
        $n = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $numero));
        if (strlen($n) < 5 || ! preg_match('/\d/', $n)) {
            return '';
        }

        return substr(hash_hmac('sha256', $n, self::cles('empreinte')[0]), 0, 40);
    }

    /** « A01234567 » devient « •••••4567 », pour le journal d'activité. */
    public static function masquer(?string $valeur): ?string
    {
        if (blank($valeur)) {
            return null;
        }

        return '•••••' . (mb_strlen($valeur) > 6 ? mb_substr($valeur, -4) : '');
    }

    // ── Fichiers ────────────────────────────────────────────────────────────

    /**
     * Chiffre un flux par blocs de 1 Mo. Chaque fichier a sa propre clé ; chaque bloc est
     * numéroté et le dernier est marqué : un bloc modifié, déplacé ou manquant se voit.
     *
     * @param resource $entree
     * @param resource $sortie
     */
    public static function chiffrerFlux($entree, $sortie): void
    {
        $sel = random_bytes(16);
        $cle = hash_hkdf('sha256', self::cles('fichier')[0], 32, 'contenu', $sel);
        self::ecrire($sortie, self::MARQUE . $sel);
        $bloc = self::lire($entree, self::BLOC);
        for ($n = 0; ; $n++) {
            $suivant = self::lire($entree, self::BLOC);
            $dernier = $suivant === '';
            $tag = '';
            $c = openssl_encrypt($bloc, self::ALGO, $cle, OPENSSL_RAW_DATA, self::numero($n), $tag, $dernier ? 'fin' : 'suite', 16);
            if ($c === false) {
                throw new \RuntimeException('Chiffrement impossible.');
            }
            self::ecrire($sortie, pack('N', strlen($c)) . $tag . $c);
            if ($dernier) {
                return;
            }
            $bloc = $suivant;
        }
    }

    /**
     * Déchiffre un flux écrit par chiffrerFlux(). Un ancien fichier en clair est recopié tel quel.
     *
     * @param resource $entree
     * @param resource $sortie
     */
    public static function dechiffrerFlux($entree, $sortie): void
    {
        $debut = self::lire($entree, strlen(self::MARQUE));
        if ($debut !== self::MARQUE) {
            self::ecrire($sortie, $debut);
            stream_copy_to_stream($entree, $sortie);

            return;
        }
        $sel = self::lire($entree, 16);
        $cles = array_map(fn ($c) => hash_hkdf('sha256', $c, 32, 'contenu', $sel), self::cles('fichier'));
        for ($n = 0; ; $n++) {
            $entete = self::lire($entree, 20);
            if (strlen($entete) !== 20) {
                throw new \RuntimeException('Fichier chiffré incomplet.');
            }
            $taille = unpack('N', substr($entete, 0, 4))[1];
            $c = $taille <= self::BLOC ? self::lire($entree, $taille) : '';
            [$clair, $dernier] = self::ouvrirBloc($c, $cles, $n, substr($entete, 4));
            if ($clair === false) {
                throw new \RuntimeException('Fichier chiffré illisible : clé différente ou fichier modifié.');
            }
            self::ecrire($sortie, $clair);
            if ($dernier) {
                return;
            }
        }
    }

    /** @return array{0: string|false, 1: bool} */
    private static function ouvrirBloc(string $c, array $cles, int $n, string $tag): array
    {
        foreach ($cles as $cle) {
            foreach (['suite' => false, 'fin' => true] as $marque => $dernier) {
                $clair = openssl_decrypt($c, self::ALGO, $cle, OPENSSL_RAW_DATA, self::numero($n), $tag, $marque);
                if ($clair !== false) {
                    return [$clair, $dernier];
                }
            }
        }

        return [false, false];
    }

    private static function numero(int $n): string
    {
        return str_repeat("\0", 8) . pack('N', $n);
    }

    /** @param resource $flux */
    private static function lire($flux, int $taille): string
    {
        $lu = '';
        while (strlen($lu) < $taille && ! feof($flux)) {
            $morceau = fread($flux, $taille - strlen($lu));
            if ($morceau === false || $morceau === '') {
                break;
            }
            $lu .= $morceau;
        }

        return $lu;
    }

    /** @param resource $flux */
    private static function ecrire($flux, string $donnees): void
    {
        for ($ecrit = 0, $total = strlen($donnees); $ecrit < $total; $ecrit += $n) {
            $n = fwrite($flux, $ecrit ? substr($donnees, $ecrit) : $donnees);
            if ($n === false || $n === 0) {
                throw new \RuntimeException('Écriture impossible : disque plein ?');
            }
        }
    }

    /** Une clé par usage, dérivée de APP_KEY ; les anciennes (APP_PREVIOUS_KEYS) ne servent qu'à lire. */
    private static function cles(string $usage): array
    {
        $toutes = array_filter([(string) config('app.key'), ...(array) config('app.previous_keys', [])]);
        if ($toutes === []) {
            throw new \RuntimeException('APP_KEY manque : rien ne peut être chiffré.');
        }

        return array_map(fn ($c) => hash_hkdf('sha256', str_starts_with($c, 'base64:') ? (string) base64_decode(substr($c, 7)) : $c, 32, 'hironda:' . $usage), array_values($toutes));
    }
}
