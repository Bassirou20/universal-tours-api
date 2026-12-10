<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        // Contrat d'erreur unifié pour TOUTE l'API : on garantit une réponse
        // JSON cohérente { message, code, errors? } avec le bon code HTTP, et
        // jamais de page HTML / stacktrace exposée. Les middlewares qui
        // renvoient déjà un JSON (trial_expired, role, tenant) ne lèvent pas
        // d'exception : ils ne passent donc pas ici et restent inchangés.
        // En production, une erreur inattendue prévient la plateforme par e-mail
        $this->reportable(fn (Throwable $e) => \App\Support\AlerteErreur::signaler($e));

        $this->renderable(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return $this->renderApiException($e, $request);
            }

            return null;
        });
    }

    /**
     * Construit la réponse JSON normalisée pour une exception côté API.
     */
    protected function renderApiException(Throwable $e, Request $request): JsonResponse
    {
        // 1) Validation → 422 { message, code, errors }
        //    message = 1er message d'erreur (UX : les toasts qui affichent
        //    .message restent parlants), errors = carte complète par champ.
        if ($e instanceof ValidationException) {
            $first = collect($e->errors())->flatten()->first();

            return $this->envelope(
                status: $e->status,
                code: 'validation_error',
                message: $first ?: 'Les données fournies sont invalides.',
                errors: $e->errors(),
            );
        }

        // 2) Non authentifié → 401
        if ($e instanceof AuthenticationException) {
            return $this->envelope(401, 'unauthenticated', 'Authentification requise.');
        }

        // 3) Non autorisé (policy/gate) → 403
        if ($e instanceof AuthorizationException) {
            return $this->envelope(403, 'forbidden', 'Action non autorisée.');
        }

        // 4) Ressource introuvable (binding / findOrFail) → 404 NEUTRE
        //    (ne révèle pas si la ressource existe dans une autre agence).
        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return $this->envelope(404, 'not_found', 'Ressource introuvable.');
        }

        // 5) Méthode HTTP non autorisée → 405
        if ($e instanceof MethodNotAllowedHttpException) {
            return $this->envelope(405, 'method_not_allowed', 'Méthode non autorisée.');
        }

        // 6) Trop de requêtes (rate limit) → 429
        if ($e instanceof TooManyRequestsHttpException) {
            return $this->envelope(429, 'too_many_requests', 'Trop de requêtes. Réessayez dans un instant.');
        }

        // 7) Autres exceptions HTTP (abort(403, '...'), etc.) : on conserve le
        //    code HTTP et le message porté par l'exception.
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return $this->envelope(
                status: $status,
                code: $this->codeForStatus($status),
                message: $e->getMessage() !== '' ? $e->getMessage() : $this->messageForStatus($status),
            );
        }

        // 8) Tout le reste = 500. En debug on expose le détail, en prod on
        //    renvoie un message générique (aucune fuite de stacktrace).
        $payload = [
            'message' => config('app.debug')
                ? $e->getMessage()
                : 'Une erreur interne est survenue. Veuillez réessayer.',
            'code'    => 'server_error',
        ];

        if (config('app.debug')) {
            $payload['exception'] = get_class($e);
            $payload['file']      = $e->getFile() . ':' . $e->getLine();
        }

        return response()->json($payload, 500);
    }

    /**
     * Réponse JSON normalisée.
     *
     * @param  array<string, array<int, string>>|null  $errors
     */
    protected function envelope(int $status, string $code, string $message, ?array $errors = null): JsonResponse
    {
        $payload = ['message' => $message, 'code' => $code];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }

    protected function codeForStatus(int $status): string
    {
        return match ($status) {
            400     => 'bad_request',
            401     => 'unauthenticated',
            403     => 'forbidden',
            404     => 'not_found',
            405     => 'method_not_allowed',
            409     => 'conflict',
            422     => 'validation_error',
            429     => 'too_many_requests',
            default => $status >= 500 ? 'server_error' : 'error',
        };
    }

    protected function messageForStatus(int $status): string
    {
        return match ($status) {
            400     => 'Requête invalide.',
            401     => 'Authentification requise.',
            403     => 'Action non autorisée.',
            404     => 'Ressource introuvable.',
            405     => 'Méthode non autorisée.',
            409     => 'Conflit avec l\'état actuel de la ressource.',
            429     => 'Trop de requêtes. Réessayez dans un instant.',
            default => $status >= 500 ? 'Une erreur interne est survenue.' : 'Erreur.',
        };
    }
}
