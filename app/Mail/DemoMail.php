<?php

namespace App\Mail;

use App\Models\AccessRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Lien personnel vers la démo vidéo, envoyé à l'agence qui l'a demandée sur le site. */
class DemoMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public AccessRequest $demande, public string $url)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Votre démo d'Hironda en vidéo");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.demo', with: [
            'duree' => config('demo.duree'),
            'jours' => config('demo.jours'),
            'essai' => rtrim((string) config('app.frontend_url'), '/') . '/signup',
        ]);
    }
}
