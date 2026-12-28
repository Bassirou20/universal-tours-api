<?php

namespace App\Console\Commands;

use App\Mail\RappelsMail;
use App\Mail\TacheMail;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\Tache;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Rappels;
use App\Support\SuiviPar;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Rappels avant les départs (voir App\Services\Rappels), une notification groupée par
 * agence, chaque matin, et le même résumé par e-mail à chaque membre. Le lundi, une
 * seconde notification : les clients de l'an dernier à relancer, et par e-mail à celui qui
 * les avait fait voyager et aux responsables.
 *
 * Chaque membre reçoit aussi ses tâches en retard et du jour, et celles qu'il a confiées à
 * d'autres (voir App\Models\Tache).
 *
 * L'équipe n'est prévenue que s'il y a du nouveau : un dossier qui entre dans la liste.
 * Une notification non lue devenue sans objet (tout est réglé) est retirée.
 */
class EnvoyerRappels extends Command
{
    protected $signature = 'notifications:rappels
        {--agency= : Limiter à une agence (id ou slug)}
        {--relances : Envoyer aussi les clients à relancer (sinon le lundi seulement)}';

    protected $description = "Prévient chaque agence de ce qu'il faut faire avant les départs";

    /** Clés gardées dans la notification pour savoir ce qui est nouveau. */
    private const MAX_CLES = 300;

    public function handle(): int
    {
        $relances = $this->option('relances') || now()->isMonday();
        // Toute agence qui utilise l'appli, essai compris (pas les comptes suspendus ou fermés)
        $agences = Agency::query()->enService()
            ->when($this->option('agency'), fn ($q, $a) => $q->where(fn ($w) => $w->where('id', (int) $a)->orWhere('slug', $a)))
            ->get();

        $envoyees = 0;
        foreach ($agences as $agence) {
            Tenant::set($agence->id, false);
            try {
                $urgents = Rappels::urgents();
                $items = array_merge(...array_values($urgents));
                [$titre, $texte] = $items ? Rappels::annonce($urgents) : ['', ''];
                if ($this->prevenir($agence->id, 'rappels', $items, $titre, $texte, '/rappels', ['compte' => array_map('count', $urgents)]) !== null) {
                    $envoyees++;
                    $this->info("[{$agence->slug}] " . Rappels::resume($urgents));
                    // Par e-mail aussi, quand une date approche : tout le monde n'ouvre pas l'appli le matin
                    RappelsMail::envoyerA($agence, $urgents);
                }

                $envoyees += $this->taches($agence);

                if ($relances) {
                    $clients = Rappels::relancer();
                    $m = count($clients);
                    $nouvelles = $this->prevenir($agence->id, 'clients_a_relancer', $clients,
                        $m === 1 ? "1 client de l'an dernier à relancer" : "{$m} clients de l'an dernier à relancer",
                        $m === 1 ? "Ce client avait voyagé avec vous à cette période l'an dernier et n'a rien acheté depuis. Proposez-lui un nouveau voyage."
                            : "Ils avaient voyagé avec vous à cette période l'an dernier et n'ont rien acheté depuis. Proposez-leur un nouveau voyage.",
                        '/rappels#relancer', ['nombre' => $m]);
                    if ($nouvelles !== null) {
                        $envoyees++;
                        $this->ecrireRelances($agence, $clients, $nouvelles);
                        $this->info("[{$agence->slug}] {$m} client(s) à relancer");
                    }
                }
            } finally {
                Tenant::reset();
            }
        }

        $this->info("=== {$envoyees} notification(s) envoyée(s), {$agences->count()} agence(s) vue(s). ===");

        return self::SUCCESS;
    }

    /**
     * Les clients de l'an dernier par e-mail : tous aux responsables, à chacun les siens.
     * Seulement à ceux qui en ont un nouveau dans leur liste.
     */
    private function ecrireRelances(Agency $agence, array $clients, array $nouvelles): void
    {
        foreach (SuiviPar::repartir($agence->id, $clients) as [$membre, $siens]) {
            if (array_intersect(array_column($siens, 'cle'), $nouvelles) === []) {
                continue;
            }
            $n = count($siens);
            $titre = $n === 1 ? "1 client de l'an dernier à relancer" : "{$n} clients de l'an dernier à relancer";
            RappelsMail::envoyerListe($membre, $titre, [RappelsMail::bloc($titre, array_map(fn (array $i) => RappelsMail::ligne('relancer', $i), $siens))], $agence->name, [
                'intro' => ($n === 1 ? 'Ce client avait voyagé' : 'Ces clients avaient voyagé') . " avec {$agence->name} à cette période l'an dernier et "
                    . ($n === 1 ? "n'a" : "n'ont") . ' rien acheté depuis. Proposez-' . ($n === 1 ? 'lui' : 'leur') . ' un nouveau voyage.',
                'chemin' => '/rappels#relancer',
                'bouton' => $n === 1 ? 'Relancer ce client' : 'Relancer ces clients',
                'pied' => 'Vous recevez cet e-mail le lundi, quand un nouveau client entre dans cette liste.',
            ]);
        }
    }

    /**
     * Une notification par membre, et le même e-mail : ses tâches en retard et celles du
     * jour, plus celles qu'il a confiées à d'autres, s'il y en a de nouvelles. Le comptable
     * ne reçoit pas celles des devis.
     */
    private function taches(Agency $agence): int
    {
        $taches = Tache::query()->aFaire()->whereNotNull('echeance')->whereDate('echeance', '<=', today())->orderBy('echeance')
            ->orderByRaw('heure is null')->orderBy('heure')
            ->with(['client' => fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom'), 'assignes'])
            ->get(['id', 'titre', 'note', 'echeance', 'heure', 'client_id', 'sujet_type', 'created_by']);
        $n = 0;
        foreach (User::query()->where('agency_id', $agence->id)->where('actif', true)->get() as $membre) {
            $id = $membre->id;
            $permises = $taches->reject(fn (Tache $t) => $membre->isComptable() && $t->sujet_type === 'cotation');
            $miennes = $permises->filter(fn (Tache $t) => $t->estPour($id))->values();
            $confiees = $permises->filter(fn (Tache $t) => $t->confieePar($id))->values();
            $toutes = $miennes->concat($confiees);
            $base = fn () => Notification::query()->where('agency_id', $agence->id)->where('user_id', $id)->where('type', 'taches_du_jour');
            $nonLues = fn () => $base()->whereNull('read_at')->whereNull('important_at')->whereNull('archived_at');
            if ($toutes->isEmpty()) {
                $nonLues()->delete();
                continue;
            }
            // La même tâche revient le jour où elle passe en retard, pas tous les matins
            $cles = $toutes->map(fn (Tache $t) => $t->id . ($t->echeance->lt(today()) ? ':retard' : ':jour'))->all();
            if (array_diff($cles, (array) ($base()->latest('id')->first()?->data['cles'] ?? [])) === []) {
                continue;
            }
            $nonLues()->delete();
            $m = $toutes->count();
            $retard = $toutes->filter(fn (Tache $t) => $t->echeance->lt(today()))->count();
            $intitule = fn (Tache $t) => $t->titre . ($t->estPour($id) ? '' : ' (' . TacheMail::pour(TacheMail::ligne($t), $id)['noms'] . ')');
            NotificationService::notifyUser($id, 'taches_du_jour', TacheMail::titreDuJour($miennes->count(), $confiees->count()),
                $toutes->take(3)->map($intitule)->implode(', ') . ($m > 3 ? ' et ' . ($m - 3) . ' de plus' : '') . ($retard > 0 ? ". {$retard} en retard." : '.'),
                $miennes->isEmpty() ? '/taches?vue=equipe' : '/taches', ['cles' => array_slice($cles, 0, self::MAX_CLES)]);
            TacheMail::envoyer($membre, TacheMail::DU_JOUR, $miennes, null, $confiees);
            $n++;
        }

        return $n;
    }

    /** Prévient l'équipe dans l'appli et renvoie les clés nouvelles ; null quand rien n'a changé. */
    private function prevenir(int $agencyId, string $type, array $items, string $titre, string $corps, string $url, array $data): ?array
    {
        $base = fn () => Notification::query()->where('agency_id', $agencyId)->where('type', $type);
        $nonLues = fn () => $base()->whereNull('read_at')->whereNull('important_at')->whereNull('archived_at');

        if ($items === []) {
            $nonLues()->delete();
            return null;
        }

        $cles = Rappels::cles($items);
        $avant = (array) ($base()->latest('id')->first()?->data['cles'] ?? []);
        $nouvelles = array_values(array_diff($cles, $avant));
        if ($nouvelles === []) {
            return null; // rien de nouveau depuis la dernière notification
        }

        $nonLues()->delete();
        NotificationService::notifyAll(
            type: $type, title: $titre, body: $corps, url: $url,
            data: $data + ['cles' => array_slice($cles, 0, self::MAX_CLES)],
            agencyId: $agencyId,
        );

        return $nouvelles;
    }
}
