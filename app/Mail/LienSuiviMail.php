<?php

namespace App\Mail;

use App\Models\Agency;
use Illuminate\Mail\Mailables\Content;

/** Lien de suivi envoyé par e-mail au client d'une agence. */
class LienSuiviMail extends MailAgence
{
    public function __construct(
        Agency $agence,
        public string $nomClient,
        public string $reference,
        public string $url,
    ) {
        parent::__construct($agence);
    }

    protected function sujet(): string
    {
        return "Suivez votre dossier {$this->reference} en ligne";
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.lien-suivi', with: ['expediteur' => $this->expediteur()]);
    }
}
