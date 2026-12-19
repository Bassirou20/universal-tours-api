<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Prévient la personne de ce qui touche à l'accès à son compte, pour qu'elle réagisse si ce n'est pas elle. */
class AlerteSecuriteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $titre, public string $fait, public string $sinon)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->titre);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.alerte-securite', with: ['url' => rtrim(config('app.frontend_url'), '/') . '/profile']);
    }

    // ── Les messages ────────────────────────────────────────────────────────

    private const REAGIR = 'Changez tout de suite votre mot de passe, puis déconnectez les autres appareils depuis votre profil.';

    public static function nouvelAppareil(User $u, string $appareil, ?string $ip): void
    {
        self::envoyer($u, 'Nouvelle connexion à votre compte Hironda',
            "Votre compte vient d'être ouvert sur un nouvel appareil : **{$appareil}**, " . self::quand() . ($ip ? " (adresse {$ip})" : '') . '.', self::REAGIR);
    }

    public static function motDePasse(User $u): void
    {
        self::envoyer($u, 'Votre mot de passe Hironda a changé', 'Le mot de passe de votre compte a été changé ' . self::quand() . '.',
            'Utilisez « Mot de passe oublié » sur la page de connexion pour reprendre votre compte, puis prévenez le responsable de votre agence.');
    }

    /** Part à l'ancienne adresse : c'est elle qui permet de s'apercevoir d'un détournement. */
    public static function adresse(User $u, string $ancienne): void
    {
        self::envoyer($u, "L'adresse de votre compte Hironda a changé",
            'Votre compte utilise maintenant l\'adresse **' . self::cacher($u->email) . '**. Ce changement a été fait ' . self::quand() . '.',
            'Prévenez tout de suite le responsable de votre agence, ou répondez à cet e-mail.', $ancienne);
    }

    public static function double(User $u, bool $active): void
    {
        self::envoyer($u, $active ? 'Double vérification activée' : 'Double vérification retirée',
            $active ? 'Un code de votre application sera demandé à chaque nouvelle connexion à votre compte Hironda.'
                : 'Votre compte Hironda ne demande plus de code à la connexion. Ce changement a été fait ' . self::quand() . '.', self::REAGIR);
    }

    private static function envoyer(User $u, string $titre, string $fait, string $sinon, ?string $a = null): void
    {
        $a ??= $u->email;
        // Après la réponse : une messagerie lente ou en panne ne bloque jamais la connexion
        defer(function () use ($u, $titre, $fait, $sinon, $a) {
            try {
                Mail::to($a)->send(new self($u, $titre, $fait, $sinon));
            } catch (\Throwable $e) {
                Log::warning('Alerte de sécurité non envoyée', ['user_id' => $u->id, 'erreur' => $e->getMessage()]);
            }
        });
    }

    private static function quand(): string
    {
        return 'le ' . now('Africa/Dakar')->locale('fr')->translatedFormat('j F Y à H:i');
    }

    /** « awa.diop@gmail.com » devient « aw•••@gmail.com ». */
    private static function cacher(string $email): string
    {
        [$nom, $domaine] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($nom, 0, 2) . '•••@' . $domaine;
    }
}
