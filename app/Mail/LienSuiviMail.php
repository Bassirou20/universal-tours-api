<?php

namespace App\Mail;

use App\Models\Agency;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Lien de suivi envoyé par email au client d'une agence. */
class LienSuiviMail extends Mailable
{
    use Queueable;

    public function __construct(
        public Agency $agence,
        public string $nomClient,
        public string $reference,
        public string $url,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) $this->agence->name),
            replyTo: $this->agence->email_contact ? [new Address($this->agence->email_contact, (string) $this->agence->name)] : [],
            subject: "Suivi de votre dossier {$this->reference}",
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.lien-suivi');
    }
}
