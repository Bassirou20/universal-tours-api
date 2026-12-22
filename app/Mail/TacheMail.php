<?php

namespace App\Mail;

use App\Models\Tache;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Tâches d'un membre par e-mail : celle qu'un collègue vient de lui confier, chaque matin
 * celles du jour et en retard (seulement s'il y a du nouveau), et un peu avant l'heure
 * d'une tâche qui en a une (voir RappelerTachesHeure).
 */
class TacheMail extends Mailable
{
    use Queueable, SerializesModels;

    public const CONFIEE = 'confiee';
    public const DU_JOUR = 'du-jour';
    public const HEURE = 'heure';

    /** Au plus, dans l'e-mail du matin : le reste est dans l'application. */
    public const MAX_LIGNES = 12;

    /**
     * @param  array<int, array{titre: string, echeance: ?string, heure: ?string, retard: bool, client: ?string, note: ?string}>  $taches
     */
    public function __construct(
        public User $membre,
        public string $cas,
        public array $taches,
        public ?string $auteur = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $n = count($this->taches);
        $retard = count(array_filter($this->taches, fn ($t) => $t['retard']));

        $premiere = $this->taches[0] ?? ['titre' => '', 'heure' => null];

        return new Envelope(subject: match ($this->cas) {
            self::CONFIEE => 'Une tâche pour vous : ' . $premiere['titre'],
            self::HEURE   => 'À ' . ($premiere['heure'] ?? '') . ' : ' . $premiere['titre'],
            default       => ($n === 1 ? "1 tâche à faire aujourd'hui" : "{$n} tâches à faire aujourd'hui") . ($retard > 0 ? ", dont {$retard} en retard" : ''),
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.taches', with: [
            'lignes' => array_slice($this->taches, 0, self::MAX_LIGNES),
            'dePlus' => max(0, count($this->taches) - self::MAX_LIGNES),
            'url' => rtrim((string) config('app.frontend_url'), '/') . '/taches',
            'agence' => $this->membre->agency?->name,
        ]);
    }

    /** Une tâche telle que l'e-mail la montre. */
    public static function ligne(Tache $t): array
    {
        $client = $t->relationLoaded('client') ? $t->client : $t->client()->withTrashed()->first();

        return [
            'titre' => (string) $t->titre,
            'echeance' => $t->echeance?->locale('fr')->isoFormat('dddd D MMMM'),
            'heure' => Tache::heureFr($t->heureCourte()),
            'retard' => $t->echeance !== null && $t->echeance->lt(today()),
            'client' => $client ? (trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) ?: null) : null,
            'note' => $t->note ? mb_strimwidth((string) $t->note, 0, 300, '…') : null,
        ];
    }

    /** Envoi sans jamais bloquer ce qui est en cours ; rien pour un membre inactif ou sans adresse. */
    public static function envoyer(User $membre, string $cas, Collection|array $taches, ?string $auteur = null): bool
    {
        $lignes = collect($taches)->map(fn ($t) => $t instanceof Tache ? self::ligne($t) : $t)->values()->all();
        if (! $membre->email || ! $membre->actif || $lignes === []) {
            return false;
        }
        try {
            Mail::to($membre->email)->send(new self($membre, $cas, $lignes, $auteur));

            return true;
        } catch (\Throwable $e) {
            Log::warning("E-mail de tâches non parti ({$cas})", ['user_id' => $membre->id, 'erreur' => $e->getMessage()]);

            return false;
        }
    }
}
