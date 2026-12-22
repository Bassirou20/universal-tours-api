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
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Rappels avant les départs (voir App\Services\Rappels), une notification groupée par
 * agence, chaque matin, et le même résumé par e-mail à chaque membre. Le lundi, une
 * seconde notification : les clients de l'an dernier à relancer.
 *
 * Chaque membre reçoit aussi ses tâches en retard et du jour (voir App\Models\Tache).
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
                if ($this->prevenir($agence->id, 'rappels', $items, $titre, $texte, '/rappels', ['compte' => array_map('count', $urgents)])) {
                    $envoyees++;
                    $this->info("[{$agence->slug}] " . Rappels::resume($urgents));
                    // Par e-mail aussi, quand une date approche : tout le monde n'ouvre pas l'appli le matin
                    RappelsMail::envoyerA($agence, $urgents);
                }

                $envoyees += $this->taches($agence);

                if ($relances) {
                    $clients = Rappels::relancer();
                    $m = count($clients);
                    if ($this->prevenir($agence->id, 'clients_a_relancer', $clients,
                        $m === 1 ? "1 client de l'an dernier à relancer" : "{$m} clients de l'an dernier à relancer",
                        $m === 1 ? "Ce client avait voyagé avec vous à cette période l'an dernier et n'a rien acheté depuis. Proposez-lui un nouveau voyage."
                            : "Ils avaient voyagé avec vous à cette période l'an dernier et n'ont rien acheté depuis. Proposez-leur un nouveau voyage.",
                        '/rappels#relancer', ['nombre' => $m])) {
                        $envoyees++;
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
     * Une notification par membre, et le même e-mail : ses tâches en retard et celles du
     * jour, s'il y en a de nouvelles. Le comptable ne reçoit pas celles des devis.
     */
    private function taches(Agency $agence): int
    {
        $taches = Tache::query()->aFaire()->whereNotNull('echeance')->whereDate('echeance', '<=', today())->orderBy('echeance')
            ->orderByRaw('heure is null')->orderBy('heure')
            ->with(['client' => fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom')])
            ->get(['id', 'titre', 'note', 'echeance', 'heure', 'assigne_a', 'client_id', 'sujet_type']);
        $n = 0;
        foreach (User::query()->where('agency_id', $agence->id)->where('actif', true)->get() as $membre) {
            $id = $membre->id;
            $miennes = $taches->filter(fn (Tache $t) => ($t->assigne_a === null || $t->assigne_a === $id)
                && ! ($membre->isComptable() && $t->sujet_type === 'cotation'))->values();
            $base = fn () => Notification::query()->where('agency_id', $agence->id)->where('user_id', $id)->where('type', 'taches_du_jour');
            $nonLues = fn () => $base()->whereNull('read_at')->whereNull('important_at')->whereNull('archived_at');
            if ($miennes->isEmpty()) {
                $nonLues()->delete();
                continue;
            }
            // La même tâche revient le jour où elle passe en retard, pas tous les matins
            $cles = $miennes->map(fn (Tache $t) => $t->id . ($t->echeance->lt(today()) ? ':retard' : ':jour'))->all();
            if (array_diff($cles, (array) ($base()->latest('id')->first()?->data['cles'] ?? [])) === []) {
                continue;
            }
            $nonLues()->delete();
            $m = $miennes->count();
            $retard = $miennes->filter(fn (Tache $t) => $t->echeance->lt(today()))->count();
            NotificationService::notifyUser($id, 'taches_du_jour',
                $m === 1 ? "1 tâche à faire aujourd'hui" : "{$m} tâches à faire aujourd'hui",
                $miennes->take(3)->pluck('titre')->implode(', ') . ($m > 3 ? ' et ' . ($m - 3) . ' de plus' : '') . ($retard > 0 ? ". {$retard} en retard." : '.'),
                '/taches', ['cles' => array_slice($cles, 0, self::MAX_CLES)]);
            TacheMail::envoyer($membre, TacheMail::DU_JOUR, $miennes);
            $n++;
        }

        return $n;
    }

    private function prevenir(int $agencyId, string $type, array $items, string $titre, string $corps, string $url, array $data): bool
    {
        $base = fn () => Notification::query()->where('agency_id', $agencyId)->where('type', $type);
        $nonLues = fn () => $base()->whereNull('read_at')->whereNull('important_at')->whereNull('archived_at');

        if ($items === []) {
            $nonLues()->delete();
            return false;
        }

        $cles = Rappels::cles($items);
        $avant = (array) ($base()->latest('id')->first()?->data['cles'] ?? []);
        if ($avant !== [] && array_diff($cles, $avant) === []) {
            return false; // rien de nouveau depuis la dernière notification
        }

        $nonLues()->delete();
        NotificationService::notifyAll(
            type: $type, title: $titre, body: $corps, url: $url,
            data: $data + ['cles' => array_slice($cles, 0, self::MAX_CLES)],
            agencyId: $agencyId,
        );

        return true;
    }
}
