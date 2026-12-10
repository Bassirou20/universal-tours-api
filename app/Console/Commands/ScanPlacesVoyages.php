<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Inscription;
use App\Services\NotificationService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Places gardées sans acompte : passé le délai de l'agence, l'équipe est prévenue une
 * fois. La place n'est jamais libérée automatiquement.
 */
class ScanPlacesVoyages extends Command
{
    protected $signature = 'voyages:scan-places {--agency= : Limiter à une agence (id)}';
    protected $description = "Prévient l'agence des places de voyage gardées sans acompte";

    public function handle(): int
    {
        $total = 0;
        $agences = Agency::query()->enService()
            ->when($this->option('agency'), fn ($q, $id) => $q->whereKey((int) $id))->get();

        foreach ($agences as $agence) {
            Tenant::set($agence->id, false);
            $retard = Inscription::query()
                ->where('statut', Inscription::INSCRIT)->where('montant_du', '>', 0)
                ->whereNull('alerte_place_le')->where('place_gardee_jusqu_au', '<', now())
                ->whereRaw(Inscription::SQL_PAYE . ' <= 0')
                ->whereHas('depart', fn ($d) => $d->whereDate('date_depart', '>=', now()->toDateString())->where('statut', '!=', 'annule'))
                ->with(['client', 'depart.voyage'])->get();

            foreach ($retard as $i) {
                NotificationService::notifyAll(
                    type:  'inscription_sans_acompte',
                    title: "Place sans acompte, {$i->reference}",
                    body:  implode(', ', array_filter([$i->client ? trim("{$i->client->prenom} {$i->client->nom}") : null, $i->intitule(), "{$i->nb_places} place" . ($i->nb_places > 1 ? 's' : '')])),
                    url:   "/inscriptions/{$i->id}",
                    data:  ['inscription_id' => $i->id],
                );
                $i->forceFill(['alerte_place_le' => now()])->saveQuietly();
                $total++;
            }
        }
        Tenant::reset();
        $this->info("{$total} alerte(s) envoyée(s).");

        return self::SUCCESS;
    }
}
