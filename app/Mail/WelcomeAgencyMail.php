<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WelcomeAgencyMail extends Mailable
{
    use Queueable, SerializesModels;

    public Agency $agency;
    public User $user;
    public string $verificationToken;
    public string $frontendUrl;

    public function __construct(Agency $agency, User $user, string $verificationToken)
    {
        $this->agency = $agency;
        $this->user = $user;
        $this->verificationToken = $verificationToken;

        // URL du frontend (configurable via .env → APP_FRONTEND_URL)
        $this->frontendUrl = rtrim(config('app.frontend_url', env('APP_FRONTEND_URL', 'http://localhost:5173')), '/');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->user->email_verified_at
                ? 'Bienvenue sur Hironda, votre agence est prête'
                : 'Bienvenue sur Hironda : confirmez votre adresse e-mail',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.welcome-agency',
            with: [
                'agency'       => $this->agency,
                'user'         => $this->user,
                'verifyUrl'    => $this->frontendUrl . '/verify-email/' . $this->verificationToken,
                'dashboardUrl' => $this->frontendUrl . '/dashboard',
                'trialEndsAt'  => $this->agency->trial_ends_at,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
