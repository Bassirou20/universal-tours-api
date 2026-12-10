<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Alerte plateforme envoyée au(x) super_admin(s) quand une nouvelle agence
 * s'inscrit (nouvel abonné en essai).
 */
class NewSubscriberMail extends Mailable
{
    use Queueable, SerializesModels;

    public Agency $agency;
    public User $owner;
    public string $frontendUrl;

    public function __construct(Agency $agency, User $owner)
    {
        $this->agency = $agency;
        $this->owner = $owner;
        $this->frontendUrl = rtrim(config('app.frontend_url', env('APP_FRONTEND_URL', 'http://localhost:5173')), '/');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Nouvel abonné : ' . $this->agency->name,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.new-subscriber',
            with: [
                'agency'     => $this->agency,
                'owner'      => $this->owner,
                'adminUrl'   => $this->frontendUrl . '/super-admin/agencies',
                'createdAt'  => $this->agency->created_at,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
