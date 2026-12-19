<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\DemoMail;
use App\Models\AccessRequest;
use App\Services\NotificationService;
use App\Support\Saisie;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Démo vidéo (PUBLIC) : une agence la demande sur le site, reçoit un lien personnel
 * par e-mail, et la vidéo ne s'ouvre qu'avec ce lien.
 */
class DemoController extends Controller
{
    /** E-mails de démo envoyés à une même adresse par jour : le formulaire ne doit pas servir à inonder quelqu'un. */
    private const MAX_PAR_ADRESSE = 3;

    public function demander(Request $request)
    {
        $data = $request->validate([
            // Le nom est repris dans l'e-mail : ni lien, ni mise en forme
            'nom'       => ['required', 'string', 'min:2', 'max:80', "regex:/^[\pL\pM][\pL\pM\s'’.\-]*$/u"],
            'email'     => ['required', Saisie::EMAIL, 'max:180'],
            'societe'   => ['required', 'string', 'min:2', 'max:180', 'regex:/\pL/u'],
            'telephone' => ['nullable', 'string', 'max:30', Saisie::TELEPHONE],
            'renvoyer'  => ['sometimes', 'boolean'],
            'site'      => ['nullable', 'string'],
        ], [
            'nom.*'     => 'Indiquez votre nom, en lettres seulement.',
            'email.*'   => "Cette adresse e-mail n'est pas valide. Vérifiez-la : c'est là que le lien est envoyé.",
            'societe.*' => 'Indiquez le nom de votre agence.',
        ]);
        $email = Str::lower(trim($data['email']));
        $envoyee = response()->json(['message' => 'Le lien de la démo est parti.', 'email' => $email], 201);

        // Champ caché du formulaire : une personne ne le voit pas, seul un robot le remplit
        if (! empty($data['site'])) {
            return $envoyee;
        }

        // Une seule demande par adresse : on ne renvoie le lien que si la personne le demande, ou si
        // elle n'a plus de lien qui marche (expiré, ou e-mail jamais parti)
        $demande = $this->demandeDe($email);
        if ($demande && $this->lienActif($demande) && ! ($data['renvoyer'] ?? false)) {
            return $this->dejaDemandee();
        }

        $cle = 'demo:' . sha1($email);
        if (RateLimiter::tooManyAttempts($cle, self::MAX_PAR_ADRESSE)) {
            return response()->json([
                'message' => "Nous avons déjà envoyé la démo plusieurs fois à cette adresse aujourd'hui. Regardez aussi dans les courriers indésirables, ou écrivez-nous sur WhatsApp.",
            ], 429);
        }
        RateLimiter::hit($cle, 86400);

        $premiere = ! $demande;
        $jeton = Str::random(43);
        $lien = ['demo_token_hash' => AccessRequest::empreinte($jeton), 'demo_expire_le' => now()->addDays((int) config('demo.jours'))];
        if ($premiere) {
            try {
                $demande = AccessRequest::create($lien + [
                    'type'       => AccessRequest::TYPE_DEMO,
                    'nom'        => trim($data['nom']),
                    'email'      => $email,
                    'telephone'  => $data['telephone'] ?? null,
                    'societe'    => trim($data['societe']),
                    'statut'     => AccessRequest::STATUT_PENDING,
                    'ip_address' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 500),
                ]);
            } catch (UniqueConstraintViolationException) {
                return $this->dejaDemandee(); // deux envois au même instant
            }
        }

        $partie = false;
        try {
            Mail::to($email)->send(new DemoMail($demande, rtrim((string) config('app.frontend_url'), '/') . '/demo/' . $jeton));
            $partie = true;
            // Seulement une fois l'e-mail parti : sinon l'ancien lien doit continuer de marcher
            $demande->update($lien + ['demo_envoyee_le' => now()]);
        } catch (\Throwable $e) {
            Log::warning('DemoMail failed', ['demande' => $demande->id, 'error' => $e->getMessage()]);
        }

        // Une seule alerte par personne, même si elle redemande le lien ; toujours si l'e-mail n'est pas parti
        if ($premiere || ! $partie) {
            NotificationService::notifySuperAdmins(
                type:  'access_request',
                title: ($partie ? 'Démo demandée' : 'Démo demandée, e-mail non parti') . ", {$demande->nom}",
                body:  collect(["Agence : {$demande->societe}", "Email : {$email}", $demande->telephone ? "Tél : {$demande->telephone}" : null])->filter()->implode(', '),
                data:  ['access_request_id' => $demande->id, 'email' => $email],
            );
        }

        if (! $partie) {
            return response()->json([
                'message' => "Votre demande est enregistrée, mais l'e-mail n'est pas parti. Réessayez dans quelques minutes, ou écrivez-nous sur WhatsApp.",
            ], 502);
        }

        return $envoyee;
    }

    private function demandeDe(string $email): ?AccessRequest
    {
        return AccessRequest::where('type', AccessRequest::TYPE_DEMO)->where('email', $email)->first();
    }

    private function lienActif(AccessRequest $demande): bool
    {
        return $demande->demo_envoyee_le && $demande->demo_expire_le?->isFuture();
    }

    /** Le formulaire reconnaît ce code et propose de renvoyer le lien. */
    private function dejaDemandee(): JsonResponse
    {
        $texte = 'La démo a déjà été envoyée à cette adresse.';

        return response()->json(['code' => 'email_deja_utilise', 'message' => $texte, 'errors' => ['email' => [$texte]]], 422);
    }

    /** La page de la démo vérifie le lien avant de montrer la vidéo. */
    public function ouvrir(string $token)
    {
        $demande = $this->demande($token);
        if ($demande instanceof JsonResponse) {
            return $demande;
        }

        return response()->json(['nom' => $demande->nom, 'expire_le' => $demande->demo_expire_le])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** La vidéo elle-même, par morceaux (le lecteur demande seulement ce qu'il va jouer). */
    public function video(string $token)
    {
        $demande = $this->demande($token);
        if ($demande instanceof JsonResponse) {
            return $demande;
        }
        $chemin = (string) config('demo.video');
        if (! is_file($chemin)) {
            Log::error('Vidéo de démo absente du serveur', ['chemin' => $chemin]);

            return response()->json(['code' => 'indisponible', 'message' => "La vidéo n'est pas disponible pour le moment. Écrivez-nous sur WhatsApp."], 503);
        }

        return response()->file($chemin, [
            'Content-Type' => 'video/mp4', 'Cache-Control' => 'private, max-age=86400', 'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function demande(string $token): AccessRequest|JsonResponse
    {
        $demande = preg_match('/^[A-Za-z0-9]{43}$/', $token)
            ? AccessRequest::where('type', AccessRequest::TYPE_DEMO)->where('demo_token_hash', AccessRequest::empreinte($token))->first()
            : null;

        return match (true) {
            ! $demande => response()->json(['code' => 'introuvable', 'message' => "Ce lien n'existe pas. Ouvrez celui de votre e-mail en entier, ou demandez-en un nouveau."], 404),
            ! $demande->demo_expire_le || $demande->demo_expire_le->isPast() => response()->json(['code' => 'expire', 'message' => "Ce lien n'est plus actif. Demandez-en un nouveau, il arrive tout de suite."], 410),
            default => $demande,
        };
    }
}
