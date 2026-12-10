<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Notification;
use App\Services\NotificationService;
use App\Services\Rappels;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Rappels avant les départs (voir App\Services\Rappels), une notification groupée par
 * agence, chaque matin. Le lundi, une seconde : les clients de l'an dernier à relancer.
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
                $n = count($items);
                if ($this->prevenir($agence->id, 'rappels', $items,
                    $n === 1 ? '1 rappel avant un départ' : "{$n} rappels avant les départs",
                    Rappels::resume($urgents), '/rappels', ['compte' => array_map('count', $urgents)])) {
                    $envoyees++;
                    $this->info("[{$agence->slug}] " . Rappels::resume($urgents));
                }

                if ($relances) {
                    $clients = Rappels::relancer();
                    $m = count($clients);
                    if ($this->prevenir($agence->id, 'clients_a_relancer', $clients,
                        $m === 1 ? "1 client de l'an dernier à relancer" : "{$m} clients de l'an dernier à relancer",
                        "Ils avaient voyagé avec vous à cette période l'an dernier", '/rappels#relancer', ['nombre' => $m])) {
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
