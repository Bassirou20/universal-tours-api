<?php

namespace App\Exceptions;

use App\Support\ErreurClaire;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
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
        // Et Sentry, s'il est branché (SENTRY_LARAVEL_DSN) : données des clients masquées avant l'envoi
        $this->reportable(fn (Throwable $e) => \Sentry\Laravel\Integration::captureUnhandledException($e));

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
                message: $first ?: ErreurClaire::message(422),
                errors: $e->errors(),
            );
        }

        // 2) Tout le reste : la cause dite simplement (App\Support\ErreurClaire).
        //    Le détail technique n'est jamais dans « message », même en développement.
        $r = ErreurClaire::pour($e);
        $payload = ['message' => $r['message'], 'code' => $r['code']] + array_filter(['reference' => $r['reference'] ?? null]);

        if (config('app.debug') && $r['status'] >= 500) {
            $payload += ['detail' => $e->getMessage(), 'exception' => get_class($e), 'file' => $e->getFile() . ':' . $e->getLine()];
        }

        return response()->json($payload, $r['status'], $r['headers'] ?? []);
    }

    /** Le code montré à l'utilisateur est écrit dans le journal, pour retrouver l'erreur. */
    protected function exceptionContext(Throwable $e)
    {
        return ['reference' => ErreurClaire::reference($e)] + parent::exceptionContext($e);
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
}
