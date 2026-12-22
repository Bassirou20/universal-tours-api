<?php

namespace App\Console\Commands;

use App\Models\DemandeVisa;
use App\Models\Reservation;
use App\Services\TvaDepenseService;
use Illuminate\Console\Command;

/**
 * Reprise des ventes avec TVA enregistrées avant le 2026-12-22 : chacune reçoit sa dépense
 * « TVA à reverser » (à régler). Relançable : une vente qui a déjà la sienne n'est pas doublée.
 * À lancer seulement avec l'accord de l'agence : une TVA déjà déclarée devra être passée « payée ».
 */
class ReprendreTva extends Command
{
    protected $signature = 'tva:reprendre {--agence= : id d\'une seule agence} {--simuler : compte sans rien écrire}';

    protected $description = 'Crée la dépense « TVA à reverser » des ventes avec TVA déjà enregistrées';

    public function handle(): int
    {
        $agence = $this->option('agence') ? (int) $this->option('agence') : null;
        if ($this->option('simuler')) {
            $r = Reservation::withoutGlobalScopes()->when($agence, fn ($q) => $q->where('agency_id', $agence))
                ->where('montant_tva', '>', 0)->whereNotIn('statut', [Reservation::STATUT_ANNULE, Reservation::STATUT_EN_ATTENTE])->count();
            $v = DemandeVisa::withoutGlobalScopes()->when($agence, fn ($q) => $q->where('agency_id', $agence))
                ->where('montant_tva', '>', 0)->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->count();
            $this->info("Ventes avec TVA due : {$r} réservation(s), {$v} demande(s) de visa. Rien n'a été écrit.");

            return self::SUCCESS;
        }
        $n = TvaDepenseService::syncAll($agence);
        $this->info("{$n} dépense(s) « TVA à reverser » tenues à jour.");

        return self::SUCCESS;
    }
}
