<?php

namespace App\Support;

use App\Models;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Ce que l'utilisateur lit quand une demande échoue : la vraie cause, dite simplement, et quoi faire.
 * Le détail technique (requête SQL, fichier, ligne) reste dans le journal du serveur.
 */
class ErreurClaire
{
    /** Ce qui n'a pas été trouvé, nommé comme à l'écran : [nom, féminin]. */
    private const FICHES = [
        Models\Reservation::class => ['Cette réservation', true],
        Models\Client::class => ['Ce client', false],
        Models\Facture::class => ['Cette facture', true],
        Models\Paiement::class => ['Ce paiement', false],
        Models\DemandeVisa::class => ['Cette demande de visa', true],
        Models\Inscription::class => ['Cette inscription', true],
        Models\Cotation::class => ['Cette cotation', true],
        Models\Dossier::class => ['Ce dossier', false],
        Models\Voyage::class => ['Ce voyage', false],
        Models\VoyageDepart::class => ['Ce départ', false],
        Models\Fournisseur::class => ['Ce fournisseur', false],
        Models\Depense::class => ['Cette dépense', true],
        Models\Tache::class => ['Cette tâche', true],
        Models\User::class => ['Cet utilisateur', false],
        Models\Notification::class => ['Cette notification', true],
    ];

    /** @return array{status: int, code: string, message: string, reference?: string, headers?: array<string, string>} */
    public static function pour(Throwable $e): array
    {
        $cause = $e->getPrevious();

        if ($e instanceof QueryException) {
            return self::base($e);
        }
        if ($e instanceof AuthenticationException) {
            return self::reponse(401);
        }
        if ($e instanceof ModelNotFoundException || $cause instanceof ModelNotFoundException) {
            $modele = $e instanceof ModelNotFoundException ? $e->getModel() : $cause->getModel();

            return self::reponse(404, isset(self::FICHES[$modele]) ? self::FICHES[$modele][0] . " n'existe plus : "
                . (self::FICHES[$modele][1] ? 'elle' : 'il') . ' a peut-être été supprimé' . (self::FICHES[$modele][1] ? 'e' : '') . '. Rechargez la liste pour voir ce qui est à jour.' : null);
        }
        if ($e instanceof InvalidSignatureException) {
            return self::reponse(403, "Ce lien n'est plus valable : il a expiré ou il est incomplet. Demandez-en un nouveau.");
        }
        if ($e instanceof AuthorizationException || $cause instanceof AuthorizationException) {
            return self::reponse(403, self::enFrancais(($e instanceof AuthorizationException ? $e : $cause)->getMessage()));
        }
        if ($e instanceof PostTooLargeException) {
            return self::reponse(413);
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $headers = array_map(strval(...), array_filter($e->getHeaders(), is_scalar(...)));
            if ($status === 429) {
                return self::reponse(429, self::attendre((int) ($headers['Retry-After'] ?? 0))) + ['headers' => $headers];
            }
            if ($status === 500) {
                return self::panne($e);
            }

            return self::reponse($status, self::enFrancais($e->getMessage())) + ['headers' => $headers];
        }

        return self::panne($e);
    }

    /**
     * Code court à nous donner : le même problème au même endroit donne toujours le même code,
     * écrit aussi dans le journal du serveur et dans l'e-mail d'alerte.
     */
    public static function reference(Throwable $e): string
    {
        // Une erreur de base de données part toujours du même fichier de Laravel : on remonte à notre code
        $lieu = $e->getFile() . ':' . $e->getLine();
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $t) {
            $fichier = str_replace('\\', '/', (string) ($t['file'] ?? ''));
            if (str_contains($fichier, '/app/') && ! str_contains($fichier, '/vendor/')) {
                $lieu = Str::after($fichier, '/app/') . ':' . ($t['line'] ?? 0);
                break;
            }
        }

        return 'H-' . strtoupper(substr(sha1(get_class($e) . $lieu), 0, 5));
    }

    public static function message(int $status): string
    {
        return match (true) {
            $status === 400 => "La demande est incomplète. Rechargez la page, puis réessayez.",
            $status === 401 => 'Votre session est terminée. Reconnectez-vous pour continuer.',
            $status === 403 => "Votre compte n'a pas le droit de faire cette action. Demandez au propriétaire ou à un administrateur de votre agence.",
            $status === 404 => "Cet élément n'existe plus : il a peut-être été supprimé. Rechargez la page pour voir ce qui est à jour.",
            $status === 405 => "Cette action n'existe plus dans votre version d'Hironda. Rechargez la page, puis réessayez.",
            $status === 409 => "Cet élément a changé pendant que vous travailliez dessus. Rechargez la page, puis refaites votre modification.",
            $status === 413 => 'Le fichier est trop lourd pour être envoyé. Choisissez un fichier plus léger, ou réduisez la photo.',
            $status === 419 => 'La page est ouverte depuis trop longtemps. Rechargez-la, puis réessayez.',
            $status === 422 => 'Un champ est mal rempli. Vérifiez le formulaire, puis réessayez.',
            $status === 429 => self::attendre(0),
            $status === 503 => 'Hironda est en cours de mise à jour. Réessayez dans une ou deux minutes.',
            $status > 500 => 'Hironda ne répond pas pour le moment. Réessayez dans une ou deux minutes.',
            default => "La demande n'a pas pu être traitée. Rechargez la page, puis réessayez.",
        };
    }

    /** Une erreur de la base de données, quand elle a une cause que l'utilisateur peut comprendre. */
    private static function base(QueryException $e): array
    {
        return match ((int) ($e->errorInfo[1] ?? 0) ?: (int) $e->getPrevious()?->getCode()) {
            1062 => self::reponse(409, 'Cet enregistrement existe déjà. Cherchez-le dans la liste avant de le créer à nouveau.'),
            1451 => self::reponse(409, "Cet élément est encore utilisé dans d'autres fiches : il ne peut pas être supprimé. Retirez-le d'abord de ces fiches."),
            1452 => self::reponse(409, "Un élément choisi dans le formulaire vient d'être supprimé. Rechargez la page, puis choisissez-en un autre."),
            1205, 1213 => self::reponse(409, 'Une autre personne enregistrait au même moment. Attendez quelques secondes, puis réessayez.'),
            1406 => self::reponse(422, 'Un des textes est trop long pour être enregistré. Raccourcissez-le, puis réessayez.'),
            1264 => self::reponse(422, "Un des nombres est trop grand pour être enregistré. Vérifiez les montants, puis réessayez."),
            1040, 2002, 2003, 2006, 2013 => self::reponse(503, 'Hironda ne peut pas lire ses données pour le moment. Réessayez dans une ou deux minutes.')
                + ['reference' => self::reference($e)],
            default => self::panne($e),
        };
    }

    private static function panne(Throwable $e): array
    {
        $reference = self::reference($e);

        return [
            'status' => 500,
            'code' => 'server_error',
            'message' => "Le problème vient d'Hironda, pas de ce que vous avez saisi. Réessayez dans quelques minutes. Si cela continue, écrivez-nous avec le code {$reference}.",
            'reference' => $reference,
        ];
    }

    private static function reponse(int $status, ?string $message = null): array
    {
        return [
            'status' => $status,
            'code' => match ($status) {
                400 => 'bad_request',
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                409 => 'conflict',
                413 => 'file_too_large',
                422 => 'validation_error',
                429 => 'too_many_requests',
                default => $status >= 500 ? 'server_error' : 'error',
            },
            'message' => $message ?: self::message($status),
        ];
    }

    private static function attendre(int $secondes): string
    {
        $delai = match (true) {
            $secondes <= 0 => 'une minute',
            $secondes < 60 => $secondes . ' seconde' . ($secondes > 1 ? 's' : ''),
            default => (int) ceil($secondes / 60) . ' minute' . ($secondes > 60 ? 's' : ''),
        };

        return "Trop d'essais à la suite. Attendez {$delai}, puis réessayez.";
    }

    /** Les messages d'origine de Laravel et Symfony sont en anglais : ils laissent la place aux nôtres. */
    private static function enFrancais(?string $message): ?string
    {
        $message = trim((string) $message);

        return $message === '' || preg_match('/^(The |This action|No query|Invalid |Unauthenticated|Unauthorized|Forbidden|Not Found|Service Unavailable|Server Error|CSRF|Too Many|Target |Method )/i', $message)
            ? null : $message;
    }
}
