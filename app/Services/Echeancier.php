<?php

namespace App\Services;

use App\Models\Facture;
use App\Models\FactureEcheance;
use App\Models\VoyageDepart;
use App\Support\FactureFilters;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paiement en plusieurs fois : les dates et montants à payer d'une facture.
 *
 *  - Le plan d'un départ (30 % à l'inscription, 30 % 90 jours avant, le solde 30 jours avant)
 *    s'applique tout seul à la facture de chaque inscription ; l'agent l'ajuste par client.
 *  - Toute autre facture se découpe à la main.
 *  - L'état de chaque échéance se calcule sur l'argent reçu, dans l'ordre des dates :
 *    payée, partielle, à venir ou en retard. Rien de tout cela n'est enregistré.
 *  - Si le montant de la facture change, la dernière échéance (le solde) absorbe l'écart.
 *  - L'échéance de la facture (due_date) suit la prochaine échéance pas encore payée.
 *
 * Les retards ne déclenchent rien chez le client : ils apparaissent dans les rappels de
 * l'agence, qui prévient elle-même le client.
 */
class Echeancier
{
    public const MAX = 12;
    public const MAX_PLAN = 6;
    private const EPS = 0.5;

    // ── Lire ────────────────────────────────────────────────────────────────

    /**
     * Les échéances d'une facture avec leur état.
     *
     * @return array<int, array{id:int, position:int, date:string, montant:float, libelle:?string, paye:float, reste:float, etat:string, retard:int}>
     */
    public static function etats(Facture $f, ?float $paye = null, ?Carbon $jour = null): array
    {
        $echeances = $f->relationLoaded('echeances') ? $f->echeances : $f->echeances()->get();
        if ($echeances->isEmpty()) {
            return [];
        }
        $paye ??= FactureDossier::paye($f);
        $jour = ($jour ?? now())->copy()->startOfDay();
        $avant = 0.0;
        $out = [];
        foreach ($echeances->sortBy([['date_echeance', 'asc'], ['position', 'asc']])->values() as $e) {
            $montant = round((float) $e->montant, 2);
            $couvert = round(max(0, min($montant, $paye - $avant)), 2);
            $reste = round($montant - $couvert, 2);
            $date = Carbon::parse($e->date_echeance)->startOfDay();
            $etat = match (true) {
                $reste <= self::EPS  => 'payee',
                $date->lt($jour)     => 'en_retard',
                $couvert > self::EPS => 'partielle',
                default              => 'a_venir',
            };
            $out[] = [
                'id' => $e->id, 'position' => (int) $e->position, 'date' => $date->toDateString(), 'montant' => $montant,
                'libelle' => $e->libelle, 'paye' => $couvert, 'reste' => $reste <= self::EPS ? 0.0 : $reste, 'etat' => $etat,
                'retard' => $etat === 'en_retard' ? (int) $date->diffInDays($jour) : 0,
            ];
            $avant += $montant;
        }

        return $out;
    }

    /** Résumé pour une ligne de liste ou une fiche : prochaine échéance et retard. */
    public static function resume(Facture $f, ?float $paye = null): ?array
    {
        $etats = self::etats($f, $paye);
        if (! $etats) {
            return null;
        }
        $ouvertes = array_values(array_filter($etats, fn ($e) => $e['etat'] !== 'payee'));
        $retard = array_values(array_filter($ouvertes, fn ($e) => $e['etat'] === 'en_retard'));

        return [
            'nombre'    => count($etats),
            'payees'    => count($etats) - count($ouvertes),
            'prochaine' => $ouvertes[0] ?? null,
            'en_retard' => ['nombre' => count($retard), 'montant' => round(array_sum(array_column($retard, 'reste')), 2)],
        ];
    }

    // ── Écrire ──────────────────────────────────────────────────────────────

    /**
     * Remplace le plan d'une facture. Une liste vide supprime le plan.
     *
     * @param array<int, array{date:string, montant:float|int|string, libelle?:?string}> $lignes
     */
    public static function definir(Facture $facture, array $lignes): void
    {
        DB::transaction(function () use ($facture, $lignes) {
            $f = Facture::whereKey($facture->id)->lockForUpdate()->firstOrFail();
            if ($f->groupe_id) {
                EncaissementService::refus("Cet achat est sur la facture de son dossier : le paiement en plusieurs fois se règle sur la facture du dossier.");
            }
            if (in_array($f->statut, FactureFilters::INACTIVES, true)) {
                EncaissementService::refus('Cette facture est annulée ou en brouillon : elle ne se paie pas en plusieurs fois.');
            }
            FactureEcheance::where('facture_id', $f->id)->delete();
            if ($lignes) {
                $propres = self::verifier($lignes, round((float) $f->montant_total, 2));
                foreach ($propres as $k => $l) {
                    FactureEcheance::create(['agency_id' => $f->agency_id, 'facture_id' => $f->id, 'position' => $k + 1] + $l);
                }
            }
            self::majEcheance($f);
        });
    }

    /**
     * Applique le plan du départ à la facture d'une inscription (à sa création seulement :
     * un plan déjà ajusté par l'agent n'est jamais écrasé). Une date passée devient aujourd'hui.
     */
    public static function appliquerPlan(Facture $f, VoyageDepart $depart): void
    {
        $plan = self::planPropre((array) ($depart->plan_paiement ?? []));
        $total = round((float) $f->montant_total, 2);
        if (! $plan || $total <= self::EPS || FactureEcheance::where('facture_id', $f->id)->exists()) {
            return;
        }
        $jour = now()->startOfDay();
        $lignes = [];
        $reparti = 0.0;
        $n = count($plan);
        foreach ($plan as $k => $p) {
            $date = $p['quand'] === 'inscription' ? $jour->copy() : Carbon::parse($depart->date_depart)->subDays((int) $p['jours'])->startOfDay();
            $montant = $k === $n - 1 ? round($total - $reparti, 2) : round($total * $p['pourcentage'] / 100);
            $reparti += $montant;
            $lignes[] = ['date_echeance' => $date->max($jour)->toDateString(), 'montant' => $montant, 'libelle' => self::libelleAuto($k, $n, $p['quand'])];
        }
        $lignes = array_values(array_filter($lignes, fn ($l) => $l['montant'] > self::EPS));
        usort($lignes, fn ($a, $b) => strcmp($a['date_echeance'], $b['date_echeance']));
        foreach ($lignes as $k => $l) {
            FactureEcheance::create(['agency_id' => $f->agency_id, 'facture_id' => $f->id, 'position' => $k + 1] + $l);
        }
        self::majEcheance($f);
    }

    /** Le montant de la facture a changé : la dernière échéance (le solde) absorbe l'écart. */
    public static function ajuster(Facture $f): void
    {
        $echeances = FactureEcheance::where('facture_id', $f->id)->orderBy('date_echeance')->orderBy('position')->get();
        if ($echeances->isEmpty()) {
            return;
        }
        $total = round((float) $f->montant_total, 2);
        if ($total <= self::EPS || $f->statut === 'annule') {
            FactureEcheance::where('facture_id', $f->id)->delete();
            self::majEcheance($f);

            return;
        }
        $ecart = round($total - (float) $echeances->sum('montant'), 2);
        if (abs($ecart) >= 0.01) {
            if ($ecart > 0) {
                $der = $echeances->last();
                $der->update(['montant' => round((float) $der->montant + $ecart, 2)]);
            } else {
                // Le total baisse : on retire en partant du solde
                $aRetirer = -$ecart;
                foreach ($echeances->reverse() as $e) {
                    if ($aRetirer <= 0.009) {
                        break;
                    }
                    $m = (float) $e->montant;
                    if ($m <= $aRetirer + 0.009) {
                        $aRetirer = round($aRetirer - $m, 2);
                        $e->delete();
                    } else {
                        $e->update(['montant' => round($m - $aRetirer, 2)]);
                        $aRetirer = 0;
                    }
                }
            }
            self::renumeroter($f);
        }
        self::majEcheance($f);
    }

    /** Positions 1, 2, 3… dans l'ordre des dates. */
    public static function renumeroter(Facture $f): void
    {
        FactureEcheance::where('facture_id', $f->id)->orderBy('date_echeance')->orderBy('position')->orderBy('id')->get()
            ->values()->each(fn (FactureEcheance $e, int $k) => $e->position === $k + 1 ? null : $e->update(['position' => $k + 1]));
    }

    /** L'échéance de la facture suit la prochaine échéance pas encore payée. */
    public static function majEcheance(Facture $f): void
    {
        $f->unsetRelation('echeances');
        $etats = self::etats($f);
        if (! $etats) {
            return;
        }
        $prochaine = collect($etats)->first(fn ($e) => $e['etat'] !== 'payee') ?? end($etats);
        if ($f->due_date?->toDateString() !== $prochaine['date']) {
            $f->forceFill(['due_date' => $prochaine['date']])->saveQuietly();
        }
    }

    // ── Plan d'un départ ────────────────────────────────────────────────────

    /** Règles de validation du plan d'un départ. */
    public static function reglesPlan(): array
    {
        return [
            'plan_paiement'               => ['sometimes', 'nullable', 'array', 'max:' . self::MAX_PLAN],
            'plan_paiement.*.pourcentage' => ['required', 'numeric', 'min:1', 'max:100'],
            'plan_paiement.*.quand'       => ['required', 'in:inscription,avant_depart'],
            'plan_paiement.*.jours'       => ['nullable', 'integer', 'min:0', 'max:400'],
        ];
    }

    /**
     * Le plan tel qu'il sera enregistré : trié du plus tôt au plus tard, et dont les parts font
     * 100 %. Vide si aucun plan.
     */
    public static function planPropre(array $plan): array
    {
        $plan = array_values(array_map(fn ($p) => [
            'pourcentage' => round((float) ($p['pourcentage'] ?? 0), 2),
            'quand'       => ($p['quand'] ?? '') === 'inscription' ? 'inscription' : 'avant_depart',
            'jours'       => ($p['quand'] ?? '') === 'inscription' ? 0 : max(0, (int) ($p['jours'] ?? 0)),
        ], array_filter($plan, fn ($p) => is_array($p) && (float) ($p['pourcentage'] ?? 0) > 0)));
        // L'inscription d'abord, puis du plus loin au plus près du départ
        usort($plan, fn ($a, $b) => [$a['quand'] === 'inscription' ? 0 : 1, -$a['jours']] <=> [$b['quand'] === 'inscription' ? 0 : 1, -$b['jours']]);

        return $plan;
    }

    /** Vérifie un plan de départ ; rend la version enregistrée (null si aucun plan). */
    public static function verifierPlan(?array $plan): ?array
    {
        $propre = self::planPropre((array) $plan);
        if (! $propre) {
            return null;
        }
        $somme = round(array_sum(array_column($propre, 'pourcentage')), 2);
        if (abs($somme - 100) > 0.01) {
            throw ValidationException::withMessages(['plan_paiement' => "Les parts du plan font {$somme} % : elles doivent faire 100 %."]);
        }
        if (count(array_filter($propre, fn ($p) => $p['quand'] === 'inscription')) > 1) {
            throw ValidationException::withMessages(['plan_paiement' => "Une seule part se paie à l'inscription."]);
        }
        $jours = array_column(array_filter($propre, fn ($p) => $p['quand'] === 'avant_depart'), 'jours');
        if (count($jours) !== count(array_unique($jours))) {
            throw ValidationException::withMessages(['plan_paiement' => 'Deux parts tombent le même jour : regroupez-les.']);
        }

        return $propre;
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    /** @return array<int, array{date_echeance:string, montant:float, libelle:?string}> */
    private static function verifier(array $lignes, float $total): array
    {
        if (count($lignes) > self::MAX) {
            throw ValidationException::withMessages(['echeances' => 'Pas plus de ' . self::MAX . ' échéances.']);
        }
        $propres = [];
        foreach ($lignes as $k => $l) {
            $montant = round((float) ($l['montant'] ?? 0), 2);
            if ($montant <= 0) {
                throw ValidationException::withMessages(["echeances.{$k}.montant" => "L'échéance " . ($k + 1) . ' doit avoir un montant.']);
            }
            try {
                $date = Carbon::parse((string) ($l['date'] ?? ''))->toDateString();
            } catch (\Throwable) {
                throw ValidationException::withMessages(["echeances.{$k}.date" => "L'échéance " . ($k + 1) . ' doit avoir une date.']);
            }
            $libelle = trim((string) ($l['libelle'] ?? ''));
            $propres[] = ['date_echeance' => $date, 'montant' => $montant, 'libelle' => $libelle !== '' ? mb_substr($libelle, 0, 100) : null];
        }
        $somme = round(array_sum(array_column($propres, 'montant')), 2);
        if (abs($somme - $total) > self::EPS) {
            throw ValidationException::withMessages(['echeances' => 'Les échéances font ' . EncaissementService::money($somme) . ' : elles doivent faire ' . EncaissementService::money($total) . '.']);
        }
        usort($propres, fn ($a, $b) => strcmp($a['date_echeance'], $b['date_echeance']));

        return $propres;
    }

    private static function libelleAuto(int $k, int $n, string $quand): string
    {
        return match (true) {
            $n === 1                              => 'Paiement',
            $k === 0 && $quand === 'inscription'  => "Acompte à l'inscription",
            $k === $n - 1                         => 'Solde',
            default                               => 'Versement ' . ($k + 1),
        };
    }

    /** @param Collection<int, FactureEcheance> $e */
    public static function presenter(Collection $e): array
    {
        return $e->map(fn (FactureEcheance $x) => ['id' => $x->id, 'position' => $x->position, 'date' => $x->date_echeance?->toDateString(), 'montant' => (float) $x->montant, 'libelle' => $x->libelle])->all();
    }
}
