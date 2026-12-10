<?php

namespace App\Services;

use App\Http\Controllers\API\DemandeVisaController;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Observers\PaiementObserver;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Reprise des ventes sans facture (réservations confirmées, visas importés) : l'agence dit
 * lesquelles sont payées, dues, ou payées en partie. Facture et paiement portent la date de la vente.
 */
class TriReservations
{
    public const NOTE = "Reprise : payé avant l'application";

    /** @return array{faites: array<int, array>, refusees: array<int, array>} */
    public static function trier(array $lignes, string $mode, ?int $userId): array
    {
        $faites = $refusees = [];
        PaiementObserver::$silencieux = true;
        try {
            foreach ($lignes as $l) {
                try {
                    $faites[] = DB::transaction(fn () => self::ligne($l, $mode, $userId));
                } catch (HttpResponseException $e) {
                    $refusees[] = ['id' => $l['id'], 'message' => $e->getResponse()->getData()->message ?? 'Refusée.'];
                }
            }
        } finally {
            PaiementObserver::$silencieux = false;
        }

        return compact('faites', 'refusees');
    }

    private static function ligne(array $l, string $mode, ?int $userId): array
    {
        if (($l['kind'] ?? 'reservation') === 'visa') {
            $v = DemandeVisa::whereKey($l['id'])->lockForUpdate()->firstOrFail();
            if ($v->statut === DemandeVisa::STATUT_ANNULE) {
                EncaissementService::refus("{$v->reference} est annulée.");
            }
            if ($v->factures()->where('statut', '!=', 'annule')->exists()) {
                EncaissementService::refus("{$v->reference} a déjà une facture.");
            }
            [$reference, $total, $date] = [$v->reference, (float) $v->montant_total, $v->created_at];
            $facture = fn () => app(DemandeVisaController::class)->ensureFacture($v);
        } else {
            $r = Reservation::whereKey($l['id'])->lockForUpdate()->firstOrFail();
            if (FacturationService::principale($r)) {
                EncaissementService::refus("{$r->reference} a déjà une facture.");
            }
            [$reference, $total, $date] = [$r->reference, (float) $r->montant_total, $r->created_at];
            $facture = fn () => FacturationService::garantir($r);
        }
        $paye = match ($l['etat']) { 'payee' => $total, 'partielle' => round((float) ($l['montant'] ?? 0), 2), default => 0.0 };
        if ($l['etat'] === 'partielle' && ($paye < 1 || $paye >= $total)) {
            EncaissementService::refus("{$reference} : indiquez un montant payé inférieur à " . EncaissementService::money($total) . '.');
        }
        $date = min(($date ?? now())->toDateString(), now()->toDateString());
        $f = $facture();
        $f->update(['date_facture' => $date]);
        if ($paye > 0) {
            EncaissementService::encaisser($f, ['montant' => $paye, 'mode_paiement' => $mode, 'date_paiement' => $date, 'notes' => self::NOTE], $userId);
        }

        return ['id' => (int) $l['id'], 'kind' => $l['kind'] ?? 'reservation', 'facture_id' => $f->id, 'paye' => $paye, 'reste' => round($total - $paye, 2)];
    }

    /** Défait un tri du jour : paiements de reprise et factures annulés, les réservations reviennent à trier. */
    public static function defaire(array $factureIds, ?int $userId): int
    {
        $n = 0;
        foreach ($factureIds as $id) {
            $n += (int) DB::transaction(function () use ($id, $userId) {
                $f = Facture::whereKey($id)->whereDate('created_at', now()->toDateString())->where('statut', '!=', 'annule')->lockForUpdate()->first();
                $ps = $f ? Paiement::where('facture_id', $f->id)->where('statut', '!=', 'annule')->get() : collect();
                if (! $f || $ps->contains(fn ($p) => $p->notes !== self::NOTE)) {
                    return 0;
                }
                $ps->each(fn ($p) => EncaissementService::annuler($p, 'Tri défait', $userId));
                $f->fresh()->update(['statut' => 'annule', 'motif_annulation' => 'Tri défait', 'annulee_le' => now(), 'annulee_par' => $userId]);

                return 1;
            });
        }

        return $n;
    }
}
