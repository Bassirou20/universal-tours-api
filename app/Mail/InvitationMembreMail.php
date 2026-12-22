<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Password;

/**
 * Lien « Choisir mon mot de passe » envoyé à un membre de l'équipe : à son ajout
 * (invitation) ou quand un responsable réinitialise son mot de passe.
 */
class InvitationMembreMail extends Mailable
{
    use Queueable, SerializesModels;

    public const INVITATION = 'invitation';
    public const REINITIALISATION = 'reinitialisation';

    public const ROLES = [
        User::ROLE_OWNER => 'Propriétaire',
        User::ROLE_ADMIN => 'Administrateur',
        User::ROLE_AGENT => 'Agent',
        User::ROLE_COMPTABLE => 'Comptable',
    ];

    public string $url;

    public function __construct(
        public User $membre,
        public Agency $agence,
        public ?User $auteur = null,
        public string $cas = self::INVITATION,
    ) {
        $jeton = Password::broker('invitations')->createToken($membre);
        $this->url = rtrim(config('app.frontend_url'), '/') . '/reset-password?' . http_build_query([
            'token' => $jeton,
            'email' => $membre->email,
            'cas' => $cas,
        ]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->cas === self::INVITATION
            ? "Vous rejoignez l'équipe de {$this->agence->name} sur Hironda"
            : 'Choisissez un nouveau mot de passe pour Hironda');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.invitation-membre', with: [
            'nomAuteur' => $this->auteur ? (trim(($this->auteur->prenom ?? '') . ' ' . ($this->auteur->nom ?? '')) ?: null) : null,
            'role' => self::ROLES[$this->membre->role] ?? 'Membre',
            'connexion' => rtrim(config('app.frontend_url'), '/') . '/login',
        ]);
    }
}
