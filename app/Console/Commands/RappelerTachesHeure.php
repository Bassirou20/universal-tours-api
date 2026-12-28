<?php

namespace App\Console\Commands;

use App\Mail\TacheMail;
use App\Models\Agency;
use App\Models\Tache;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Toutes les 5 minutes : une tâche prévue à une heure précise est rappelée un peu avant
 * (AVANCE minutes), par notification et par e-mail, aux personnes désignées, ou à toute
 * l'équipe si elle est pour tout le monde, et à celui qui l'a confiée. Une seule fois par
 * tâche : changer le jour ou l'heure remet le rappel en route (TacheController::rappelHeure).
 *
 * Si le serveur a manqué un passage, le rappel part encore jusqu'à RATTRAPAGE minutes
 * après l'heure ; au-delà, il est trop tard pour être utile.
 */
class RappelerTachesHeure extends Command
{
    protected $signature = 'taches:heure {--agency= : Limiter à une agence (id ou slug)}';

    protected $description = "Rappelle par e-mail les tâches dont l'heure approche";

    public const AVANCE = 30;
    public const RATTRAPAGE = 120;

    public function handle(): int
    {
        $maintenant = now();
        $jusqua = $maintenant->copy()->addMinutes(self::AVANCE);
        $depuis = $maintenant->copy()->subMinutes(self::RATTRAPAGE);

        $agences = Agency::query()->enService()
            ->when($this->option('agency'), fn ($q, $a) => $q->where(fn ($w) => $w->where('id', (int) $a)->orWhere('slug', $a)))
            ->get();

        $envoyes = 0;
        foreach ($agences as $agence) {
            Tenant::set($agence->id, false);
            try {
                $taches = Tache::query()->aFaire()->whereNotNull('heure')->whereNull('rappel_heure_le')
                    ->whereDate('echeance', '>=', $depuis->toDateString())->whereDate('echeance', '<=', $jusqua->toDateString())
                    ->with(['client' => fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom'), 'assignes'])
                    ->get()
                    ->filter(fn (Tache $t) => $t->moment()?->betweenIncluded($depuis, $jusqua))
                    ->sortBy(fn (Tache $t) => $t->moment())->values();
                if ($taches->isEmpty()) {
                    continue;
                }
                $equipe = User::query()->where('agency_id', $agence->id)->where('actif', true)->get();
                foreach ($taches as $t) {
                    // Réservée d'abord : deux passages simultanés n'envoient pas deux fois
                    if (Tache::query()->whereKey($t->id)->whereNull('rappel_heure_le')->update(['rappel_heure_le' => now()]) !== 1) {
                        continue;
                    }
                    $ligne = TacheMail::ligne($t);
                    foreach ($this->destinataires($t, $equipe) as $membre) {
                        $pour = TacheMail::pour($ligne, $membre->id);
                        NotificationService::notifyUser($membre->id, 'tache_heure', 'À ' . Tache::heureFr($t->heureCourte()) . ' : ' . $t->titre,
                            NotificationService::phrases($pour['lui'] ? null : 'Confiée à ' . $pour['noms'],
                                $t->note ? mb_strimwidth((string) $t->note, 0, 160, '…') : "C'est bientôt l'heure de cette tâche."), '/taches', ['tache_id' => $t->id]);
                        TacheMail::envoyer($membre, TacheMail::HEURE, [$ligne]);
                        $envoyes++;
                    }
                    $this->info("[{$agence->slug}] {$t->titre} à " . $t->heureCourte());
                }
            } finally {
                Tenant::reset();
            }
        }

        $this->info("=== {$envoyes} rappel(s) d'heure envoyé(s). ===");

        return self::SUCCESS;
    }

    /**
     * Les personnes désignées et celui qui leur a confié la tâche ; sans personne désignée,
     * toute l'équipe (le comptable ne reçoit pas les devis).
     */
    private function destinataires(Tache $t, Collection $equipe): Collection
    {
        if ($t->assignes->isNotEmpty()) {
            return $equipe->filter(fn (User $u) => $t->estPour($u->id) || $t->confieePar($u->id))->values();
        }

        return $equipe->reject(fn (User $u) => $u->isComptable() && $t->sujet_type === 'cotation')->values();
    }
}
