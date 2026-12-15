<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * E-mails d'abonnement au propriétaire de l'agence : fin d'essai, échéance, retard,
 * suspension et reçu de paiement.
 */
class AbonnementMail extends Mailable
{
    use Queueable, SerializesModels;

    public const ESSAI_BIENTOT_FINI = 'essai-bientot-fini';
    public const ESSAI_TERMINE = 'essai-termine';
    public const ECHEANCE = 'echeance';
    public const RETARD = 'retard';
    public const SUSPENDU = 'suspendu';
    public const RECU = 'recu';

    public function __construct(
        public Agency $agence,
        public string $cas,
        public ?SubscriptionPayment $paiement = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $nom = $this->agence->name;
        $date = fn ($d) => $d ? $d->locale('fr')->isoFormat('LL') : '';

        return new Envelope(subject: match ($this->cas) {
            self::ESSAI_BIENTOT_FINI => "Votre essai Hironda se termine le {$date($this->agence->trial_ends_at)}",
            self::ESSAI_TERMINE => 'Votre essai Hironda est terminé : choisissez votre formule',
            self::ECHEANCE => "Votre abonnement Hironda arrive à échéance le {$date($this->agence->next_billing_at)}",
            self::RETARD => "Abonnement Hironda de {$nom} : paiement en retard",
            self::SUSPENDU => "Compte Hironda de {$nom} suspendu",
            default => "Reçu de paiement Hironda, {$nom}",
        });
    }

    public function content(): Content
    {
        $a = $this->agence;
        $p = $this->paiement;
        $grace = (int) config('billing.grace_days', 7);

        return new Content(markdown: 'emails.abonnement', with: [
            'proprietaire' => self::proprietaire($a),
            'abonnementUrl' => rtrim(config('app.frontend_url'), '/') . '/agency/abonnement',
            'formule' => SubscriptionService::nom($p?->plan ?? $a->plan),
            'finEssai' => $a->trial_ends_at?->locale('fr')->isoFormat('LL'),
            'joursRestants' => $a->daysLeftInTrial(),
            'echeance' => $a->next_billing_at?->locale('fr')->isoFormat('LL'),
            'suspensionLe' => $a->next_billing_at?->copy()->addDays($grace)->locale('fr')->isoFormat('LL'),
            'montant' => $p ? SubscriptionService::montant((int) $p->amount, $p->currency) : null,
            'debut' => $p?->paid_at?->locale('fr')->isoFormat('LL'),
            'test' => $p && $p->provider === SubscriptionPayment::PROVIDER_FAKE,
            'formules' => collect(SubscriptionService::formulesProposees())->map(function ($f) {
                $prix = SubscriptionService::priceFor($f);
                $mois = SubscriptionService::cycleMonths();

                return SubscriptionService::nom($f) . ' : ' . ($prix === null ? 'sur devis'
                    : SubscriptionService::montant($prix) . ($mois === 1 ? ' par mois' : " pour {$mois} mois"));
            })->all(),
        ]);
    }

    /** Le propriétaire, sinon un administrateur de l'agence. */
    public static function proprietaire(Agency $agence): ?User
    {
        return ($agence->owner_id ? User::find($agence->owner_id) : null)
            ?? User::where('agency_id', $agence->id)->whereIn('role', [User::ROLE_OWNER, User::ROLE_ADMIN])
                ->where('actif', true)->orderByRaw("role = 'owner' desc")->first();
    }

    /** Envoi sans jamais bloquer le traitement en cours (paiement, tâche planifiée). */
    public static function envoyer(Agency $agence, string $cas, ?SubscriptionPayment $paiement = null): bool
    {
        $destinataire = self::proprietaire($agence);
        if (! $destinataire?->email) {
            return false;
        }
        try {
            Mail::to($destinataire->email)->send(new self($agence, $cas, $paiement));

            return true;
        } catch (\Throwable $e) {
            Log::warning("E-mail d'abonnement non parti ({$cas})", ['agency_id' => $agence->id, 'erreur' => $e->getMessage()]);

            return false;
        }
    }
}
