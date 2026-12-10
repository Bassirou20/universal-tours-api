<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Facture;
use App\Models\Reservation;
use App\Observers\PaiementObserver;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reprise des anciennes factures. Sans --appliquer, ne fait que lire.
 *  - double vide : deux factures actives de même montant pour une réservation, l'une sans
 *    aucun paiement. Elle est annulée (son numéro et sa ligne restent) ;
 *  - statut faux : recalculé sur les paiements reçus.
 * Tout ce qui demande un avis est seulement listé.
 */
class ReparerFactures extends Command
{
    protected $signature = 'factures:reparer {--agence= : Id de l\'agence} {--appliquer : Écrire les corrections}';
    protected $description = 'Annule les factures en double vides et recalcule les statuts';

    public function handle(): int
    {
        $ecrire = (bool) $this->option('appliquer');
        foreach (Agency::query()->when($this->option('agence'), fn ($q, $a) => $q->whereKey((int) $a))->get() as $agence) {
            Tenant::set($agence->id, false);
            try {
                DB::transaction(fn () => $this->agence($agence, $ecrire));
            } finally {
                Tenant::reset();
            }
        }
        $this->info($ecrire ? 'Corrections écrites.' : 'Lecture seule : ajoutez --appliquer pour écrire.');

        return self::SUCCESS;
    }

    private function agence(Agency $agence, bool $ecrire): void
    {
        $doubles = $statuts = 0;
        $montant = 0.0;
        $actives = Facture::whereNotNull('reservation_id')->where('nature', Facture::DOSSIER)->where('statut', '!=', 'annule')
            ->with('paiements')->orderBy('id')->lockForUpdate()->get()->groupBy('reservation_id');
        foreach ($actives->filter(fn ($g) => $g->count() > 1) as $rid => $g) {
            $vides = $g->filter(fn (Facture $f) => $f->paiements->isEmpty());
            $garde = $g->reject(fn (Facture $f) => $f->paiements->isEmpty())->first() ?? $g->last();
            foreach ($vides->where('id', '!=', $garde->id) as $f) {
                if (abs((float) $f->montant_total - (float) $garde->montant_total) > 0.5) {
                    continue;
                }
                $doubles++;
                $montant += (float) $f->montant_total;
                $ecrire && $f->update(['statut' => 'annule', 'motif_annulation' => "Double de {$garde->numero}", 'annulee_le' => now()]);
                $g->forget($g->search(fn ($x) => $x->id === $f->id));
            }
            if ($g->count() > 1) {
                $this->warn("  À voir : réservation #{$rid}, factures " . $g->map(fn ($f) => "{$f->numero} ({$f->montant_total})")->implode(' et '));
            }
        }
        foreach (Facture::whereNotIn('statut', ['annule', 'brouillon'])->get() as $f) {
            $paye = (float) $f->paiements()->where('statut', 'recu')->sum('montant');
            $juste = $paye <= 0 ? 'emis' : ($paye + 0.00001 >= (float) $f->montant_total ? 'paye_totalement' : 'paye_partiellement');
            if ($f->statut !== $juste) {
                $statuts++;
                $ecrire && PaiementObserver::syncStatut($f);
            }
        }
        if ($doubles || $statuts) {
            $this->line("[{$agence->slug}] doubles vides : {$doubles} (" . number_format($montant, 0, ',', ' ') . "), statuts à recalculer : {$statuts}");
        }
        foreach (Reservation::where('statut', Reservation::STATUT_ANNULE)->whereHas('factures', fn ($q) => $q->where('statut', '!=', 'annule')->where('nature', Facture::DOSSIER))->get() as $r) {
            $this->warn("  À voir : {$r->reference} est annulée mais sa facture est active");
        }
        foreach (Facture::where('nature', Facture::DOSSIER)->where('statut', '!=', 'annule')->whereHas('reservation', fn ($q) => $q->where('statut', '!=', Reservation::STATUT_ANNULE))->with('reservation')->get() as $f) {
            if (abs((float) $f->montant_total - (float) $f->reservation->montant_total) > 0.5) {
                $this->warn("  À voir : {$f->numero} vaut {$f->montant_total}, sa réservation {$f->reservation->reference} vaut {$f->reservation->montant_total}");
            }
        }
    }
}
