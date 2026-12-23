<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;
use Throwable;

/**
 * Ce qui part chez Sentry (alertes d'erreur) : la panne, jamais les données des clients.
 *
 * Masqués avant l'envoi : e-mails, numéros (téléphone, passeport), valeurs des requêtes SQL,
 * jetons des liens envoyés aux clients et valeurs des paramètres d'adresse. Le corps des
 * requêtes et les cookies ne partent jamais (config/sentry.php). On garde le numéro du compte
 * et de l'agence, pour savoir qui a eu l'erreur, et le code montré à l'utilisateur.
 */
class SentryFiltre
{
    /** En-têtes utiles au diagnostic ; les autres (Authorization, Cookie…) ne partent pas. */
    private const ENTETES = ['user-agent', 'accept', 'content-type', 'content-length', 'origin'];

    public static function avantEnvoi(Event $event, ?EventHint $hint = null): ?Event
    {
        $exception = $hint?->exception;
        $sql = $exception instanceof QueryException ? $exception->getSql() : null;

        foreach ($event->getExceptions() as $bag) {
            $bag->setValue(self::masquer(self::sansValeursSql($bag->getValue(), $sql)));
        }

        if ($event->getMessage() !== null) {
            $event->setMessage(
                self::masquer($event->getMessage()),
                array_map(fn ($p) => is_string($p) ? self::masquer($p) : $p, $event->getMessageParams()),
                $event->getMessageFormatted() !== null ? self::masquer($event->getMessageFormatted()) : null,
            );
        }

        $event->setRequest(self::requete($event->getRequest()));
        $event->setBreadcrumb(array_map(fn (Breadcrumb $b) => self::filAriane($b), $event->getBreadcrumbs()));

        if ($exception instanceof Throwable) {
            $event->setTag('reference', ErreurClaire::reference($exception));
        }
        self::qui($event);

        return $event;
    }

    /** Masque ce qui ressemble à une donnée personnelle dans un texte libre. */
    public static function masquer(string $texte): string
    {
        $texte = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[e-mail]', $texte) ?? $texte;
        // Jetons des liens clients (suivi, documents, démo…) : lettres ET chiffres, 24 signes ou plus
        // (les noms de tables, sans chiffres, restent lisibles)
        $texte = preg_replace(
            '/(?<![A-Za-z0-9_\-])(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{24,}(?![A-Za-z0-9_\-])/',
            '[jeton]',
            $texte
        ) ?? $texte;

        // Téléphones et numéros de passeport : 6 chiffres ou plus, espaces et tirets compris
        return preg_replace('/\+?\d(?:[\s.\-]?\d){5,}/', '[numéro]', $texte) ?? $texte;
    }

    /** « … (SQL: insert … values (Moussa, …)) » devient « … (SQL: insert … values (?, …)) ». */
    public static function sansValeursSql(string $texte, ?string $sql = null): string
    {
        if (! str_contains($texte, 'SQLSTATE')) {
            return $texte;
        }
        $texte = preg_replace("/'[^']*'/", "'?'", $texte) ?? $texte;
        $pos = strpos($texte, 'SQL: ');

        return $pos === false ? $texte : substr($texte, 0, $pos) . 'SQL: ' . ($sql ?? '[masqué]') . ')';
    }

    /** Adresse appelée : jetons et valeurs des paramètres masqués, ni corps ni cookies. */
    private static function requete(array $requete): array
    {
        if (isset($requete['url']) && is_string($requete['url'])) {
            $requete['url'] = self::adresse($requete['url']);
        }
        if (isset($requete['query_string'])) {
            $requete['query_string'] = self::parametres($requete['query_string']);
        }
        if (isset($requete['headers']) && is_array($requete['headers'])) {
            $requete['headers'] = array_filter(
                $requete['headers'],
                fn ($nom) => in_array(strtolower((string) $nom), self::ENTETES, true),
                ARRAY_FILTER_USE_KEY
            );
        }
        unset($requete['data'], $requete['cookies'], $requete['env']);

        return $requete;
    }

    private static function adresse(string $url): string
    {
        $morceaux = explode('?', $url, 2);
        $chemin = self::masquer($morceaux[0]);

        return isset($morceaux[1]) ? $chemin . '?' . self::parametres($morceaux[1]) : $chemin;
    }

    /** « recherche=Moussa&page=2 » devient « recherche=…&page=… » (les noms restent, utiles). */
    private static function parametres(mixed $parametres): string|array
    {
        if (is_array($parametres)) {
            return array_map(fn () => '…', $parametres);
        }
        $paires = array_filter(explode('&', (string) $parametres), fn ($p) => $p !== '');

        return implode('&', array_map(fn ($p) => explode('=', $p, 2)[0] . '=…', $paires));
    }

    private static function filAriane(Breadcrumb $b): Breadcrumb
    {
        if ($b->getMessage() !== null) {
            $b = $b->withMessage(self::masquer(self::sansValeursSql($b->getMessage())));
        }
        foreach ($b->getMetadata() as $cle => $valeur) {
            if (is_string($valeur)) {
                $b = $b->withMetadata($cle, $cle === 'url' ? self::adresse($valeur) : self::masquer($valeur));
            } elseif (is_array($valeur)) {
                $b = $b->withMetadata($cle, '[masqué]');
            }
        }

        return $b;
    }

    /** Numéro du compte et de l'agence, seulement si la connexion est déjà connue (aucune requête en plus). */
    private static function qui(Event $event): void
    {
        try {
            $garde = auth()->guard();
            if (! method_exists($garde, 'hasUser') || ! $garde->hasUser()) {
                return;
            }
            $u = $garde->user();
            $event->setUser(UserDataBag::createFromUserIdentifier((string) $u->getAuthIdentifier()));
            $event->setTag('agence', (string) ($u->agency_id ?? 'aucune'));
        } catch (Throwable) {
            // Sans le compte, l'alerte part quand même
        }
    }
}
