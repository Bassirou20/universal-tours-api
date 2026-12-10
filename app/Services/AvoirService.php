<?php

namespace App\Services;

use App\Models\ClientAvoir;
use App\Models\Facture;
use App\Models\Paiement;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Pont entre la CAISSE (paiements/factures) et le PORTEFEUILLE d'avoirs.
 *
 * Règle métier : régler une facture « par avoir » ne doit jamais être un geste
 * manuel en double (saisir un paiement PUIS une utilisation d'avoir). On
 * centralise ici la consommation pour garantir que les deux registres restent
 * cohérents et que le solde du client ne puisse pas passer dans le rouge.
 *
 * Le miroir est TRAÇABLE : chaque ligne ClientAvoir(utilisation) générée par un
 * paiement porte son `paiement_id`. Quand ce paiement est ensuite supprimé ou
 * modifié, on annule/ajuste précisément le miroir (reverse / sync) — sans quoi
 * le solde du client resterait amputé à tort.
 */
class AvoirService
{
    /** Tolérance pour les comparaisons de montants décimaux. */
    private const EPSILON = 0.00001;

    /**
     * Impute `$montant` sur l'avoir du client de la facture, en miroir d'un
     * paiement de mode « avoir ».
     *
     * Appelé À L'INTÉRIEUR de la transaction du paiement : si le solde est
     * insuffisant, on lève une HttpResponseException (422) qui fait rollback
     * du paiement déjà inséré — la caisse et l'avoir restent donc atomiques.
     *
     * Le verrou pessimiste (lockForUpdate) empêche la double-consommation en
     * cas de requêtes concurrentes sur le même client.
     */
    public static function consumeForFacture(Facture $facture, float $montant, ?int $userId, ?int $paiementId = null): ClientAvoir
    {
        $clientId = $facture->clientId();

        if (! $clientId) {
            self::fail("Impossible de régler par avoir : cette facture n'est rattachée à aucun client.");
        }

        $solde = self::lockSolde($clientId);

        if ($montant > $solde + self::EPSILON) {
            self::fail(
                "Solde d'avoir insuffisant : le client dispose de "
                . number_format($solde, 0, ',', ' ') . ' XOF.'
            );
        }

        return ClientAvoir::create([
            'client_id'   => $clientId,
            'user_id'     => $userId,
            'facture_id'  => $facture->id,
            'paiement_id' => $paiementId,
            'type'        => 'utilisation',
            'montant'     => $montant,
            'solde_apres' => round($solde - $montant, 2),
            'reference'   => 'AV-PAY-' . now()->format('ymd') . '-' . strtoupper(substr(uniqid(), -4)),
            'notes'       => 'Règlement par avoir — facture ' . ($facture->numero ?? ('#' . $facture->id)),
            'date_avoir'  => now()->toDateString(),
        ]);
    }

    /**
     * Aligne le miroir d'avoir sur l'état COURANT d'un paiement (après update).
     *
     * Idempotent : on retire l'ancien miroir (le solde « remonte » d'autant) puis,
     * si le paiement compte toujours comme un règlement « avoir » effectif
     * (mode = avoir + statut reçu), on reconsomme le nouveau montant. La
     * revérification du solde se fait donc « à neuf » et lève une 422 (→ rollback
     * de l'update) si le client n'a plus assez d'avoir. À appeler DANS la
     * transaction de l'update.
     */
    public static function syncForPaiement(Paiement $paiement, ?int $userId): void
    {
        $existant = ClientAvoir::where('paiement_id', $paiement->id)
            ->where('type', 'utilisation')
            ->first();

        $clientId = $existant?->client_id;

        if ($existant) {
            $existant->delete();
        }

        $estReglementAvoir = $paiement->mode_paiement === Paiement::MODE_AVOIR
            && $paiement->statut === 'recu';

        if ($estReglementAvoir) {
            // consumeForFacture revérifie le solde et crée le nouveau miroir.
            self::consumeForFacture(
                $paiement->facture,
                (float) $paiement->montant,
                $userId,
                $paiement->id
            );
            $clientId = $paiement->facture->clientId() ?? $clientId;
        }

        // On recale les snapshots solde_apres restants (le miroir a bougé).
        if ($clientId) {
            self::recomputeChain((int) $clientId);
        }
    }

    /**
     * Annule le miroir d'avoir d'un paiement (avant sa suppression).
     *
     * Supprime la/les ligne(s) ClientAvoir(utilisation) générée(s) par ce
     * paiement et recale la chaîne des soldes : le crédit du client est restauré
     * exactement comme si le règlement par avoir n'avait jamais eu lieu.
     * À appeler DANS la transaction de suppression du paiement.
     */
    public static function reverseForPaiement(Paiement $paiement): void
    {
        $miroirs = ClientAvoir::where('paiement_id', $paiement->id)
            ->where('type', 'utilisation')
            ->get();

        if ($miroirs->isEmpty()) {
            return;
        }

        $clientId = (int) $miroirs->first()->client_id;
        ClientAvoir::whereIn('id', $miroirs->pluck('id'))->delete();

        self::recomputeChain($clientId);
    }

    /**
     * Recalcule les snapshots `solde_apres` de toutes les lignes d'un client
     * dans l'ordre de création (id croissant). À utiliser après toute
     * insertion/suppression « au milieu » de la chaîne.
     */
    public static function recomputeChain(int $clientId): void
    {
        $lignes = ClientAvoir::where('client_id', $clientId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $running = 0.0;
        foreach ($lignes as $ligne) {
            $running += $ligne->type === 'depot'
                ? (float) $ligne->montant
                : -(float) $ligne->montant;

            $soldeApres = round(max(0, $running), 2);
            if (abs((float) $ligne->solde_apres - $soldeApres) > self::EPSILON) {
                $ligne->update(['solde_apres' => $soldeApres]);
            }
        }
    }

    /** Solde courant du client, verrouillé contre la concurrence. */
    private static function lockSolde(int $clientId): float
    {
        $depots = (float) ClientAvoir::where('client_id', $clientId)
            ->where('type', 'depot')
            ->lockForUpdate()
            ->sum('montant');

        $utilisations = (float) ClientAvoir::where('client_id', $clientId)
            ->where('type', 'utilisation')
            ->lockForUpdate()
            ->sum('montant');

        return max(0, $depots - $utilisations);
    }

    /**
     * Lève une 422 au format standard de l'API ({message}). HttpResponseException
     * provoque le rollback de la transaction englobante tout en conservant le
     * message tel quel pour le frontend.
     */
    private static function fail(string $message): never
    {
        throw new HttpResponseException(
            response()->json(['message' => $message], 422)
        );
    }
}
