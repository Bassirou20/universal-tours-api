<?php

namespace App\Mail;

use App\Models\Agency;
use App\Support\ExpediteurAgence;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * E-mail d'une agence à son client : il part de l'adresse de la plateforme mais au nom
 * de l'agence, et les réponses vont à l'agence.
 */
abstract class MailAgence extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Agency $agence)
    {
    }

    abstract protected function sujet(): string;

    public function envelope(): Envelope
    {
        $reponses = ExpediteurAgence::reponses($this->agence);

        return new Envelope(
            from: new Address((string) config('mail.from.address'), (string) $this->agence->name),
            replyTo: $reponses ? [new Address($reponses, (string) $this->agence->name)] : [],
            subject: $this->sujet(),
        );
    }

    /** Variables communes aux vues : l'agence telle que le client la voit. */
    protected function expediteur(): array
    {
        return ExpediteurAgence::pour($this->agence);
    }
}
