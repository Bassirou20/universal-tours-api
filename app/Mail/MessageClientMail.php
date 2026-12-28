<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use App\Support\TexteMessage;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailables\Content;

/**
 * Message écrit par l'agence (modèle ou texte libre) envoyé par e-mail à son client,
 * avec ses documents en PDF (facture, reçu, devis, proposition).
 */
class MessageClientMail extends MailAgence
{
    /**
     * @param  array<int, array{nom: string, contenu: string}>  $pieces
     */
    public function __construct(
        Agency $agence,
        public string $objet,
        public string $texte,
        public array $pieces = [],
        ?User $membre = null,
    ) {
        parent::__construct($agence, $membre);
    }

    protected function sujet(): string
    {
        return $this->objet;
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.message-client',
            text: 'emails.message-client-texte',
            with: [
                'expediteur' => $this->expediteur(),
                'corpsHtml' => TexteMessage::enHtml($this->texte),
                'corpsTexte' => TexteMessage::enTexte($this->texte),
                'nomsPieces' => array_column($this->pieces, 'nom'),
            ],
        );
    }

    public function attachments(): array
    {
        return array_map(
            fn (array $p) => Attachment::fromData(fn () => $p['contenu'], $p['nom'])->withMime('application/pdf'),
            $this->pieces,
        );
    }
}
