<?php

namespace App\Console\Commands;

use App\Mail\RappelsMail;
use App\Models\Agency;
use App\Models\Inscription;
use App\Services\NotificationService;
use App\Support\SuiviPar;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * Places gardées sans acompte : passé le délai de l'agence, l'équipe est prévenue une
 * fois dans l'appli, et par e-mail celui qui a fait l'inscription et les responsables.
 * La place n'est jamais libérée automatiquement.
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

            $items = [];
            foreach ($retard as $i) {
                NotificationService::notifyAll(
                    type:  'inscription_sans_acompte',
                    title: 'Aucun acompte reçu : ' . NotificationService::nom($i->client),
                    body:  NotificationService::phrases(
                        implode(', ', array_filter([$i->intitule(), NotificationService::pluriel((int) $i->nb_places, 'place')])),
                        "L'acompte était attendu avant le " . $i->place_gardee_jusqu_au->format('d/m/Y à H:i'),
                        'Relancez le client, ou annulez son inscription pour libérer ' . ($i->nb_places > 1 ? 'les places' : 'la place'),
                    ),
                    url:   "/inscriptions/{$i->id}",
                    data:  ['inscription_id' => $i->id],
                );
                $i->forceFill(['alerte_place_le' => now()])->saveQuietly();
                $items[] = ['suivi_par' => SuiviPar::id($i), 'id' => $i->id, 'nom' => NotificationService::nom($i->client),
                    'quoi' => implode(', ', array_filter([$i->intitule(), NotificationService::pluriel((int) $i->nb_places, 'place'), 'acompte attendu avant le ' . $i->place_gardee_jusqu_au->format('d/m/Y à H:i')]))];
                $total++;
            }
            $this->ecrire($agence, $items);
        }
        Tenant::reset();
        $this->info("{$total} alerte(s) envoyée(s).");

        return self::SUCCESS;
    }

    /** Un e-mail par personne concernée, avec toutes ses inscriptions de ce passage. */
    private function ecrire(Agency $agence, array $items): void
    {
        foreach (SuiviPar::repartir($agence->id, $items) as [$membre, $siennes]) {
            $n = count($siennes);
            RappelsMail::envoyerListe($membre, $n === 1 ? "Aucun acompte reçu : {$siennes[0]['nom']}" : "{$n} inscriptions sans acompte",
                [RappelsMail::bloc($n === 1 ? '1 inscription sans acompte' : "{$n} inscriptions sans acompte", $siennes)], $agence->name, [
                    'intro' => "La date prévue pour l'acompte est passée chez {$agence->name}. Relancez le client, ou annulez l'inscription pour libérer les places : elles restent gardées en attendant.",
                    'chemin' => $n === 1 ? "/inscriptions/{$siennes[0]['id']}" : '/inscriptions',
                    'bouton' => $n === 1 ? "Voir l'inscription" : 'Voir les inscriptions',
                    'pied' => 'Cet e-mail part une seule fois par inscription.',
                ]);
        }
    }
}
