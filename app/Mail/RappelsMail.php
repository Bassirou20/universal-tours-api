<?php

namespace App\Mail;

use App\Models\Agency;
use App\Models\User;
use App\Services\Rappels;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Les rappels du matin par e-mail (voir App\Services\Rappels) : ce qui approche, rangé par
 * sorte, avec quelques dossiers chacune. Part avec la notification, donc seulement quand un
 * nouveau dossier entre dans la liste. Jamais de numéro de passeport.
 *
 * Le même e-mail sert aux autres rappels (factures à relancer, inscriptions sans acompte,
 * clients de l'an dernier) avec ses propres phrases : voir envoyerListe.
 */
class RappelsMail extends Mailable
{
    use Queueable, SerializesModels;

    /** Dossiers montrés par sorte : le reste est sur la page Rappels. */
    public const PAR_SORTE = 5;

    /** Quand l'e-mail ne parle que d'une chose, il peut en montrer plus. */
    public const PAR_LISTE = 10;

    /**
     * @param  array<int, array{titre: string, lignes: array<int, array{nom: string, quoi: string}>, dePlus: int}>  $sortes
     * @param  array{intro?: string, chemin?: string, bouton?: string, pied?: string}  $textes  sans eux, ceux des rappels avant les départs
     */
    public function __construct(public User $membre, public string $titre, public array $sortes, public ?string $agence = null, public array $textes = [])
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->titre);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.rappels', with: [
            'url' => rtrim((string) config('app.frontend_url'), '/') . ($this->textes['chemin'] ?? '/rappels'),
            'intro' => $this->textes['intro'] ?? 'Des dates approchent' . ($this->agence ? " chez {$this->agence}" : '') . ". Voici ce qu'il faut préparer.",
            'bouton' => $this->textes['bouton'] ?? 'Ouvrir les rappels',
            'pied' => $this->textes['pied'] ?? 'Vous recevez cet e-mail quand un nouveau dossier entre dans vos rappels.',
        ]);
    }

    /**
     * Un bloc de l'e-mail : son titre et ses premières lignes.
     *
     * @param  array<int, array{nom: string, quoi: string}>  $lignes
     */
    public static function bloc(string $titre, array $lignes, int $max = self::PAR_LISTE): array
    {
        return ['titre' => $titre, 'lignes' => array_slice($lignes, 0, $max), 'dePlus' => max(0, count($lignes) - $max)];
    }

    /** Un rappel à un membre, sans jamais bloquer les suivants. */
    public static function envoyerListe(User $membre, string $titre, array $sortes, ?string $agence, array $textes): bool
    {
        try {
            Mail::to($membre->email)->send(new self($membre, $titre, $sortes, $agence, $textes));

            return true;
        } catch (\Throwable $e) {
            Log::warning('E-mail de rappel non parti', ['user_id' => $membre->id, 'sujet' => $textes['chemin'] ?? '/rappels', 'erreur' => $e->getMessage()]);

            return false;
        }
    }

    /** À chaque membre actif qui a une adresse ; le comptable ne reçoit pas les devis à relancer. */
    public static function envoyerA(Agency $agence, array $urgents): int
    {
        $n = 0;
        foreach (User::query()->where('agency_id', $agence->id)->where('actif', true)->whereNotNull('email')->get() as $membre) {
            $siens = $membre->isComptable() ? array_diff_key($urgents, ['cotations' => true]) : $urgents;
            $siens = array_filter($siens);
            if ($siens === []) {
                continue;
            }
            [$titre] = Rappels::annonce($siens);
            try {
                Mail::to($membre->email)->send(new self($membre, $titre, self::sortes($siens), $agence->name));
                $n++;
            } catch (\Throwable $e) {
                Log::warning('E-mail des rappels non parti', ['user_id' => $membre->id, 'erreur' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /** Une sorte de rappel par bloc, dans l'ordre de la page. */
    public static function sortes(array $urgents): array
    {
        $sortes = [];
        foreach (Rappels::LIBELLES as $cle => [$un, $plusieurs]) {
            $items = $urgents[$cle] ?? [];
            if ($items === []) {
                continue;
            }
            $n = count($items);
            $sortes[] = self::bloc($n . ' ' . ($n > 1 ? $plusieurs : $un), array_map(fn (array $i) => self::ligne($cle, $i), $items), self::PAR_SORTE);
        }

        return $sortes;
    }

    /** « Fatou Diop » et « Oumrah de mars, départ le 12/03, reste 630 000 F ». */
    public static function ligne(string $cle, array $i): array
    {
        $date = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : null;
        $argent = fn ($m) => number_format((float) $m, 0, ',', "\u{202F}") . ' F';
        $depart = $i['date'] ?? null ? 'départ le ' . $date($i['date']) : null;
        $quoi = match ($cle) {
            'reste'       => [$depart, isset($i['montant']) ? 'reste ' . $argent($i['montant']) : null],
            'echeances'   => [($i['libelle'] ?? null) ?: 'échéance', 'du ' . $date($i['date'] ?? null), isset($i['montant']) ? $argent($i['montant']) : null, ! empty($i['en_retard']) ? 'en retard' : null],
            'prestations' => [$depart, isset($i['nombre']) ? $i['nombre'] . ' à réserver' : null, ! empty($i['option']) ? "option jusqu'au " . $date($i['option']) : null],
            'passeports'  => [! empty($i['expiration']) ? "passeport valable jusqu'au " . $date($i['expiration']) : null, $depart],
            'visas'       => [$depart, $i['etape'] ?? null],
            'relancer'    => [! empty($i['date']) ? 'voyage du ' . $date($i['date']) : null],
            'cotations'   => [! empty($i['date']) ? 'envoyé le ' . $date($i['date']) : null, isset($i['jours']) ? "sans réponse depuis {$i['jours']} jours" : null],
            default       => [$depart],
        };
        $nom = ($cle === 'passeports' ? ($i['personne'] ?? null) : null) ?: ($i['client'] ?? null) ?: ($i['detail'] ?? 'Dossier');
        $detail = $nom !== ($i['detail'] ?? null) ? ($i['detail'] ?? null) : null;

        return ['nom' => (string) $nom, 'quoi' => implode(', ', array_filter([$detail, ...$quoi]))];
    }
}
