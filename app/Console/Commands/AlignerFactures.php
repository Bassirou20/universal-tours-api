<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Facture;
use App\Models\Reservation;
use App\Services\EncaissementService;
use App\Services\FacturationService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/**
 * La facture d'une vente doit porter tout ce que le client doit : prix d'achat ET frais de
 * l'agence. Depuis le 10/12/2026 elle suit chaque changement de prix (ReservationObserver),
 * mais des factures plus anciennes sont restées à un ancien montant (prix changé avant, ou
 * frais lus 1 000 fois trop petits par un vieil import) : la vente paraît payée alors que les
 * frais manquent.
 *
 * Sans --ecrire : montre seulement. Avec --ecrire : une facture PLUS BASSE que sa vente reprend
 * le total de la vente, son état (payée, partielle) se recalcule ; aucun paiement n'est touché.
 * Une facture plus haute que sa vente n'est jamais baissée ici (le client a pu payer plus) :
 * elle est seulement signalée, comme une vente qui a plusieurs factures actives.
 */
class AlignerFactures extends Command
{
    protected $signature = 'factures:aligner {--agency= : Limiter à une agence (id ou slug)} {--ref= : Seulement ces ventes (références séparées par des virgules)}
        {--sans-reste : Seulement celles où le client a déjà tout payé (la correction ne crée aucun reste)} {--ecrire : Corriger (sinon, montre seulement)}';

    protected $description = 'Remet sur chaque facture de vente le total de la vente (prix d\'achat + frais de l\'agence)';

    public function handle(): int
    {
        $ecrire = (bool) $this->option('ecrire');
        $refs = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('ref')))));
        $sansReste = (bool) $this->option('sans-reste');
        $agences = Agency::query()
            ->when($this->option('agency'), fn ($q, $a) => $q->where(fn ($w) => $w->where('id', (int) $a)->orWhere('slug', $a)))
            ->get();

        $corrigees = 0;
        $doubles = 0;
        $hautes = 0;
        foreach ($agences as $agence) {
            Tenant::set($agence->id, false);
            try {
                $ventes = Reservation::query()->where('statut', '!=', Reservation::STATUT_ANNULE)
                    ->when($refs, fn ($q) => $q->whereIn('reference', $refs))
                    ->whereHas('factures', fn ($q) => $q->where('nature', Facture::DOSSIER)->whereNotIn('statut', ['annule', 'brouillon']))
                    ->orderBy('id')->get();
                foreach ($ventes as $r) {
                    $actives = Facture::where('reservation_id', $r->id)->where('nature', Facture::DOSSIER)->whereNotIn('statut', ['annule', 'brouillon'])->count();
                    $f = FacturationService::principale($r);
                    if (! $f || abs((float) $f->montant_total - (float) $r->montant_total) < 0.5) {
                        if ($actives > 1) {
                            $doubles++;
                            $this->line("[{$agence->slug}] {$r->reference} : {$actives} factures actives pour une même vente, à vérifier");
                        }
                        continue;
                    }
                    $recu = EncaissementService::paye($f);
                    if ((float) $f->montant_total > (float) $r->montant_total) {
                        $hautes++;
                        $this->line(sprintf('[%s] %s : facture %s plus haute que la vente (%s pour %s), reçu %s, à vérifier : pas touchée',
                            $agence->slug, $r->reference, $f->numero, self::f($f->montant_total), self::f($r->montant_total), self::f($recu)));
                        continue;
                    }
                    $avant = max(0, (float) $f->montant_total - $recu);
                    $apres = max(0, (float) $r->montant_total - $recu);
                    if ($sansReste && $apres > 0.5) {
                        continue;
                    }
                    $this->line(sprintf('[%s] %s : facture %s %s → %s (vente : achat %s + frais %s) ; reçu %s ; reste %s → %s%s',
                        $agence->slug, $r->reference, $f->numero, self::f($f->montant_total), self::f($r->montant_total),
                        self::f($r->montant_sous_total), self::f($r->montant_taxes), self::f($recu), self::f($avant), self::f($apres),
                        $actives > 1 ? " ; {$actives} factures actives, à vérifier" : ''));
                    if ($ecrire) {
                        FacturationService::suivrePrix($r);
                    }
                    $corrigees++;
                    $doubles += $actives > 1 ? 1 : 0;
                }
            } finally {
                Tenant::reset();
            }
        }

        $this->info(($ecrire ? "=== {$corrigees} facture(s) corrigée(s)" : "=== {$corrigees} facture(s) à corriger (rien n'est changé sans --ecrire)")
            . ", {$hautes} facture(s) plus haute(s) que leur vente, {$doubles} vente(s) avec plusieurs factures. ===");

        return self::SUCCESS;
    }

    private static function f($n): string
    {
        return number_format((float) $n, 0, ',', ' ');
    }
}
