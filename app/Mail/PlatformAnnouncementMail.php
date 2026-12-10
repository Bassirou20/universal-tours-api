<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Annonce plateforme envoyée par le super_admin à toutes les agences
 * (maintenance, nouveauté, information importante).
 *
 * Le corps est rédigé en Markdown par le super_admin et rendu tel quel.
 */
class PlatformAnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $announcementTitle;
    public string $announcementBody;
    public ?string $ctaUrl;
    public ?string $ctaLabel;

    public function __construct(string $title, string $body, ?string $ctaUrl = null, ?string $ctaLabel = null)
    {
        $this->announcementTitle = $title;
        $this->announcementBody = $body;
        $this->ctaUrl = $ctaUrl;
        $this->ctaLabel = $ctaLabel;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->announcementTitle,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.platform-announcement',
            with: [
                'title'    => $this->announcementTitle,
                'body'     => $this->announcementBody,
                'ctaUrl'   => $this->ctaUrl,
                'ctaLabel' => $this->ctaLabel,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
