<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Message écrit par le super-admin au propriétaire d'une agence (page Toutes les agences). */
class MessageProprietaireMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $proprietaire, public Agency $agence, public string $sujet, public string $texte)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->sujet);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.message-proprietaire', with: [
            'url' => rtrim((string) config('app.frontend_url'), '/') . '/dashboard',
        ]);
    }
}
