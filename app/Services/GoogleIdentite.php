<?php

namespace App\Services;

use App\Exceptions\GoogleIdentiteInvalide;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Vérifie le jeton d'identité (« ID token ») renvoyé par le bouton
 * « Continuer avec Google » (Google Identity Services).
 *
 * Tout est vérifié ici, sans bibliothèque externe :
 *   - signature RS256 avec les clés publiques de Google (mises en cache selon
 *     l'en-tête Cache-Control de Google, rechargées si une clé inconnue arrive) ;
 *   - émetteur Google, destinataire = notre client OAuth, jeton non expiré ;
 *   - adresse email confirmée par Google.
 *
 * @see https://developers.google.com/identity/gsi/web/guides/verify-google-id-token
 */
class GoogleIdentite
{
    public const CERTS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const EMETTEURS = ['accounts.google.com', 'https://accounts.google.com'];

    /** Décalage d'horloge toléré entre Google et ce serveur, en secondes. */
    private const MARGE = 60;

    private const CLE_CACHE = 'google:cles-publiques';

    public static function configuree(): bool
    {
        return filled(config('services.google.client_id'));
    }

    /**
     * @return array{sub: string, email: string, prenom: string, nom: string}
     *
     * @throws GoogleIdentiteInvalide
     */
    public function verifier(string $jeton): array
    {
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '') {
            throw new GoogleIdentiteInvalide("La connexion avec Google n'est pas activée.");
        }

        $parties = explode('.', $jeton);
        if (count($parties) !== 3) {
            throw new GoogleIdentiteInvalide();
        }
        [$entete64, $charge64, $signature64] = $parties;

        $entete = json_decode((string) self::base64Url($entete64), true);
        $charge = json_decode((string) self::base64Url($charge64), true);
        $signature = self::base64Url($signature64);
        if (! is_array($entete) || ! is_array($charge) || $signature === null) {
            throw new GoogleIdentiteInvalide();
        }

        // Seul RS256 est accepté : jamais « none » ni un algorithme choisi par l'expéditeur
        if (($entete['alg'] ?? null) !== 'RS256' || ! is_string($entete['kid'] ?? null) || $entete['kid'] === '') {
            throw new GoogleIdentiteInvalide();
        }

        $pem = $this->clePublique($entete['kid']);
        $cle = $pem ? openssl_pkey_get_public($pem) : false;
        if (! $cle || openssl_verify($entete64 . '.' . $charge64, $signature, $cle, OPENSSL_ALGO_SHA256) !== 1) {
            throw new GoogleIdentiteInvalide();
        }

        $maintenant = time();
        if (! in_array($charge['iss'] ?? null, self::EMETTEURS, true)
            || ($charge['aud'] ?? null) !== $clientId
            || ! is_numeric($charge['exp'] ?? null) || (int) $charge['exp'] < $maintenant - self::MARGE
            || (is_numeric($charge['iat'] ?? null) && (int) $charge['iat'] > $maintenant + self::MARGE)
            || ! is_string($charge['sub'] ?? null) || $charge['sub'] === '') {
            throw new GoogleIdentiteInvalide();
        }

        $email = is_string($charge['email'] ?? null) ? trim($charge['email']) : '';
        $confirme = ($charge['email_verified'] ?? false) === true || ($charge['email_verified'] ?? null) === 'true';
        if ($email === '' || ! $confirme) {
            throw new GoogleIdentiteInvalide("Votre adresse Google n'est pas confirmée par Google : utilisez l'email et le mot de passe.");
        }

        return [
            'sub'    => $charge['sub'],
            'email'  => $email,
            'prenom' => trim((string) ($charge['given_name'] ?? '')),
            'nom'    => trim((string) ($charge['family_name'] ?? '')),
        ];
    }

    /** Clé publique PEM de Google pour ce « kid », ou null. */
    private function clePublique(string $kid): ?string
    {
        $cles = Cache::get(self::CLE_CACHE);
        if (! is_array($cles) || ! isset($cles[$kid])) {
            // Clé inconnue : Google a peut-être changé ses clés. Un seul rechargement
            // par minute, pour qu'un jeton forgé ne fasse pas appeler Google en boucle.
            if (! is_array($cles) || Cache::add(self::CLE_CACHE . ':recharge', 1, 60)) {
                $cles = $this->chargerCles() ?? (is_array($cles) ? $cles : []);
            }
        }

        return $cles[$kid] ?? null;
    }

    /** @return array<string, string>|null  kid => PEM */
    private function chargerCles(): ?array
    {
        try {
            $reponse = Http::timeout(5)->acceptJson()->get(self::CERTS_URL);
        } catch (\Throwable $e) {
            Log::warning('Google : clés publiques injoignables', ['erreur' => $e->getMessage()]);

            return null;
        }
        if (! $reponse->successful()) {
            Log::warning('Google : clés publiques refusées', ['statut' => $reponse->status()]);

            return null;
        }

        $cles = [];
        foreach ((array) $reponse->json('keys', []) as $jwk) {
            if (($jwk['kty'] ?? null) !== 'RSA' || empty($jwk['kid']) || empty($jwk['n']) || empty($jwk['e'])) {
                continue;
            }
            $n = self::base64Url((string) $jwk['n']);
            $e = self::base64Url((string) $jwk['e']);
            if ($n !== null && $e !== null) {
                $cles[(string) $jwk['kid']] = self::pem($n, $e);
            }
        }

        // Durée donnée par Google (Cache-Control: max-age), bornée entre 5 min et 1 jour
        preg_match('/max-age=(\d+)/', (string) $reponse->header('Cache-Control'), $m);
        $duree = min(86400, max(300, (int) ($m[1] ?? 3600)));
        Cache::put(self::CLE_CACHE, $cles, $duree);

        return $cles;
    }

    private static function base64Url(string $texte): ?string
    {
        $brut = base64_decode(strtr($texte, '-_', '+/') . str_repeat('=', (4 - strlen($texte) % 4) % 4), true);

        return $brut === false ? null : $brut;
    }

    /** Clé publique RSA (modulo n, exposant e) au format PEM « SubjectPublicKeyInfo ». */
    private static function pem(string $n, string $e): string
    {
        $rsa = self::der(0x30, self::entier($n) . self::entier($e));
        // AlgorithmIdentifier : rsaEncryption (1.2.840.113549.1.1.1) + NULL
        $algorithme = hex2bin('300d06092a864886f70d0101010500');
        $spki = self::der(0x30, $algorithme . self::der(0x03, "\x00" . $rsa));

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function entier(string $octets): string
    {
        $octets = ltrim($octets, "\x00");
        if ($octets === '' || ord($octets[0]) > 0x7F) {
            $octets = "\x00" . $octets;
        }

        return self::der(0x02, $octets);
    }

    private static function der(int $type, string $contenu): string
    {
        $longueur = strlen($contenu);
        if ($longueur < 0x80) {
            return chr($type) . chr($longueur) . $contenu;
        }
        $octets = ltrim(pack('N', $longueur), "\x00");

        return chr($type) . chr(0x80 | strlen($octets)) . $octets . $contenu;
    }
}
