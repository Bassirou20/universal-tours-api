<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\ExpediteurAgence;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * E-mail d'une agence à son client : il part de l'adresse de la plateforme mais au nom
 * de l'agence, et les réponses vont à l'agence. Quand un membre le signe, son nom précède
 * celui de l'agence et les réponses lui arrivent aussi.
 */
abstract class MailAgence extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Agency $agence, public ?User $membre = null)
    {
    }

    abstract protected function sujet(): string;

    public function envelope(): Envelope
    {
        $nom = $this->membre ? NotificationService::nom($this->membre, '') : '';
        $personnelle = ExpediteurAgence::adresseDe($this->membre);
        $agence = ExpediteurAgence::reponses($this->agence);
        $reponses = $personnelle ? [new Address($personnelle, $nom ?: null)] : [];
        if ($agence && strcasecmp($agence, (string) $personnelle) !== 0) {
            $reponses[] = new Address($agence, (string) $this->agence->name);
        }

        return new Envelope(
            from: new Address((string) config('mail.from.address'), $nom !== '' ? "{$nom}, {$this->agence->name}" : (string) $this->agence->name),
            replyTo: $reponses,
            subject: $this->sujet(),
        );
    }

    /** Variables communes aux vues : l'agence telle que le client la voit. */
    protected function expediteur(): array
    {
        return ExpediteurAgence::pour($this->agence);
    }
}
