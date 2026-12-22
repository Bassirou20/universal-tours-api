<?php

namespace App\Mail;

use App\Models\AccesSupport;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Accès du support à une agence, par e-mail : la demande au propriétaire, puis sa réponse
 * au super-admin qui l'a faite.
 */
class AccesSupportMail extends Mailable
{
    use Queueable, SerializesModels;

    public const DEMANDE = 'demande';
    public const ACCORDEE = 'accordee';
    public const REFUSEE = 'refusee';

    public function __construct(public User $destinataire, public string $cas, public AccesSupport $acces)
    {
    }

    public function envelope(): Envelope
    {
        $agence = $this->acces->agency?->name ?? 'votre agence';

        return new Envelope(subject: match ($this->cas) {
            self::DEMANDE  => "L'équipe Hironda demande l'accès à {$agence}",
            self::ACCORDEE => "Accès accordé : {$agence}",
            default        => "Accès refusé : {$agence}",
        });
    }

    public function content(): Content
    {
        $front = rtrim((string) config('app.frontend_url'), '/');
        $nom = fn (?User $u) => $u ? (trim("{$u->prenom} {$u->nom}") ?: null) : null;

        return new Content(markdown: 'emails.acces-support', with: [
            'agence' => $this->acces->agency?->name ?? 'votre agence',
            'demandeur' => $nom($this->acces->demandeur),
            'decideur' => $nom($this->acces->decideur),
            'duree' => $this->acces->duree_heures === 1 ? '1 heure' : "{$this->acces->duree_heures} heures",
            'jusqua' => $this->acces->expire_le?->locale('fr')->isoFormat('dddd D MMMM [à] H[ h ]mm'),
            'url' => $this->cas === self::DEMANDE ? "{$front}/agency/settings?acces={$this->acces->id}#acces-support" : "{$front}/super-admin/agencies",
        ]);
    }

    public static function envoyer(User $destinataire, string $cas, AccesSupport $acces): bool
    {
        if (! $destinataire->email) {
            return false;
        }
        try {
            Mail::to($destinataire->email)->send(new self($destinataire, $cas, $acces));

            return true;
        } catch (\Throwable $e) {
            Log::warning("E-mail d'accès du support non parti ({$cas})", ['user_id' => $destinataire->id, 'erreur' => $e->getMessage()]);

            return false;
        }
    }
}
