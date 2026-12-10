<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\SubscriptionPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Alerte plateforme envoyée au(x) super_admin(s) quand une agence convertit
 * son essai en abonnement payant (premier paiement réussi).
 */
class SubscriptionPaidMail extends Mailable
{
    use Queueable, SerializesModels;

    public Agency $agency;
    public SubscriptionPayment $payment;
    public string $frontendUrl;

    public function __construct(Agency $agency, SubscriptionPayment $payment)
    {
        $this->agency = $agency;
        $this->payment = $payment;
        $this->frontendUrl = rtrim(config('app.frontend_url', env('APP_FRONTEND_URL', 'http://localhost:5173')), '/');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Nouvel abonnement payé : ' . $this->agency->name,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.subscription-paid',
            with: [
                'agency'   => $this->agency,
                'payment'  => $this->payment,
                'adminUrl' => $this->frontendUrl . '/super-admin/revenue',
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
