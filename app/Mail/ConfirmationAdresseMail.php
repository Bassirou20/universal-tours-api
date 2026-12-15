<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Nouveau lien de confirmation, quand l'utilisateur le redemande depuis l'application. */
class ConfirmationAdresseMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $jeton)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirmez votre adresse e-mail');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.confirmation-adresse', with: [
            'url' => rtrim(config('app.frontend_url'), '/') . '/verify-email/' . $this->jeton,
        ]);
    }
}
