<?php

namespace App\Mail;

use App\Models\Tache;
use App\Models\User;
use App\Services\NotificationService;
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
 * d'une tâche qui en a une (voir RappelerTachesHeure). Celui qui a confié une tâche à
 * d'autres reçoit les mêmes rappels, avec le nom des personnes qui doivent la faire.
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
     * @param  array<int, array{titre: string, echeance: ?string, heure: ?string, retard: bool, client: ?string, note: ?string, personnes?: array<int, string>}>  $taches  à faire par le membre
     * @param  array<int, array>  $confiees  celles qu'il a confiées à d'autres (e-mail du matin)
     */
    public function __construct(
        public User $membre,
        public string $cas,
        public array $taches,
        public ?string $auteur = null,
        public array $confiees = [],
    ) {
    }

    public function envelope(): Envelope
    {
        $retard = count(array_filter([...$this->taches, ...$this->confiees], fn ($t) => $t['retard']));

        $premiere = $this->taches[0] ?? ['titre' => '', 'heure' => null];

        return new Envelope(subject: match ($this->cas) {
            self::CONFIEE => 'Une tâche pour vous : ' . $premiere['titre'],
            self::HEURE   => 'À ' . ($premiere['heure'] ?? '') . ' : ' . $premiere['titre'],
            default       => self::titreDuJour(count($this->taches), count($this->confiees)) . match (true) {
                $retard === 0 => '', count($this->taches) + count($this->confiees) === 1 => ', en retard', default => ", dont {$retard} en retard",
            },
        });
    }

    /** « 2 tâches à faire aujourd'hui et 1 confiée à vos collègues » : la notification et l'objet de l'e-mail. */
    public static function titreDuJour(int $siennes, int $confiees): string
    {
        $s = fn (int $n) => $n > 1 ? 's' : '';
        if ($siennes === 0) {
            return $confiees === 1 ? "1 tâche que vous avez confiée est à faire aujourd'hui" : "{$confiees} tâches que vous avez confiées sont à faire aujourd'hui";
        }

        return "{$siennes} tâche{$s($siennes)} à faire aujourd'hui" . ($confiees > 0 ? " et {$confiees} confiée{$s($confiees)} à vos collègues" : '');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.taches', with: [
            'lignes' => array_slice($this->taches, 0, self::MAX_LIGNES),
            'dePlus' => max(0, count($this->taches) - self::MAX_LIGNES),
            'suivies' => array_slice($this->confiees, 0, self::MAX_LIGNES),
            'suiviesDePlus' => max(0, count($this->confiees) - self::MAX_LIGNES),
            'pour' => self::pour($this->taches[0] ?? [], $this->membre->id),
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
            'personnes' => $t->assignes->mapWithKeys(fn (User $u) => [$u->id => NotificationService::nom($u, 'Sans nom')])->all(),
        ];
    }

    /**
     * Les autres personnes de la tâche, vues par ce membre : à qui il l'a confiée, ou avec qui il la fait.
     *
     * @return array{lui: bool, noms: string}
     */
    public static function pour(array $ligne, int $membreId): array
    {
        $personnes = $ligne['personnes'] ?? [];
        $autres = array_diff_key($personnes, [$membreId => true]);

        return ['lui' => $personnes === [] || isset($personnes[$membreId]), 'noms' => collect($autres)->join(', ', ' et ')];
    }

    /** Envoi sans jamais bloquer ce qui est en cours ; rien pour un membre inactif ou sans adresse. */
    public static function envoyer(User $membre, string $cas, Collection|array $taches, ?string $auteur = null, Collection|array $confiees = []): bool
    {
        $presenter = fn (Collection|array $liste) => collect($liste)->map(fn ($t) => $t instanceof Tache ? self::ligne($t) : $t)->values()->all();
        $lignes = $presenter($taches);
        $suivies = $presenter($confiees);
        if (! $membre->email || ! $membre->actif || ($lignes === [] && $suivies === [])) {
            return false;
        }
        try {
            Mail::to($membre->email)->send(new self($membre, $cas, $lignes, $auteur, $suivies));

            return true;
        } catch (\Throwable $e) {
            Log::warning("E-mail de tâches non parti ({$cas})", ['user_id' => $membre->id, 'erreur' => $e->getMessage()]);

            return false;
        }
    }
}
