<?php

namespace App\Observers;

use App\Models\Facture;
use App\Models\Paiement;
use App\Services\Echeancier;
use App\Services\FactureDossier;
use App\Services\NotificationService;
use App\Support\FactureFilters;

/**
 * Un paiement, quel que soit le parcours (fiche réservation, demande de visa,
 * page Factures, acompte à la création, avoir) :
 *  - met à jour le statut de sa facture (emis / paye_partiellement / paye_totalement) ;
 *  - notifie l'équipe « Paiement reçu », puis « Facture soldée » au passage à payée.
 * Exécuté dans la même transaction que l'encaissement : si celui-ci échoue
 * (ex. avoir insuffisant), rien n'est enregistré ni notifié.
 */
class PaiementObserver
{
    /** Reprise en lot : les statuts suivent, sans une notification par ligne. */
    public static bool $silencieux = false;

    public function created(Paiement $paiement): void
    {
        $facture = $paiement->facture()->first();
        if (! $facture) {
            return;
        }
        // Achat regroupé : le client ne connaît que la facture de son dossier
        $groupe = $facture->groupe_id ? Facture::find($facture->groupe_id) : null;
        $avantGroupe = $groupe?->statut;
        [$avant, $apres] = self::syncStatut($facture);

        // Un montant négatif rend de l'argent au client : ce n'est pas un paiement reçu
        if (self::$silencieux || $paiement->statut !== 'recu' || (float) $paiement->montant < 0) {
            return;
        }
        if ($groupe) {
            self::notifierPaiement($groupe, (float) $paiement->montant, [(string) $paiement->mode_paiement], $paiement->id, (string) $avantGroupe, (string) $groupe->fresh()->statut, $facture);

            return;
        }
        self::notifierPaiement($facture, (float) $paiement->montant, [(string) $paiement->mode_paiement], $paiement->id, $avant, $apres);
    }

    /**
     * « Paiement reçu », puis « Facture soldée » au passage à payée.
     *
     * @param array<int, string> $modes un seul, ou tous ceux du versement
     */
    public static function notifierPaiement(Facture $facture, float $montant, array $modes, int $paiementId, string $avant, string $apres, ?Facture $achat = null): void
    {
        [$client, $url, $objet] = self::contexte($achat ?? $facture);
        $ref = $facture->numero ?? ('#' . $facture->id);
        $texte = number_format($montant, 0, ',', ' ') . ' ' . ($facture->devise ?? 'XOF');
        $reste = (float) Facture::query()->whereKey($facture->id)->selectRaw(FactureFilters::SQL_RESTE . ' as reste')->value('reste');
        $pour = implode(', ', array_filter([$objet, "facture {$ref}"]));
        $enModes = implode(' + ', array_filter(array_map(self::modeLabel(...), $modes)));

        NotificationService::notifyAll(
            type:  'payment_received',
            title: "Paiement reçu, {$texte}",
            body:  NotificationService::phrases(
                ($client ?? 'Client sans nom') . ", pour {$pour}",
                $enModes ? "Payé par : {$enModes}" : null,
                $reste > 0.5 ? 'Il reste ' . number_format($reste, 0, ',', ' ') . ' ' . ($facture->devise ?? 'XOF') . ' à encaisser' : null,
            ),
            url:   $url,
            data:  ['facture_id' => $facture->id, 'paiement_id' => $paiementId],
        );

        if ($apres === 'paye_totalement' && $avant !== 'paye_totalement') {
            NotificationService::notifyAll(
                type:  'invoice_paid',
                title: 'Facture soldée : ' . ($client ?? $ref),
                body:  NotificationService::phrases('Tout est payé pour ' . implode(', ', array_filter([$objet, "facture {$ref}"])), "Plus rien à encaisser"),
                url:   $url,
                data:  ['facture_id' => $facture->id],
            );
        }
    }

    public function updated(Paiement $paiement): void
    {
        if ($paiement->wasChanged(['statut', 'montant', 'facture_id']) && ($f = $paiement->facture()->first())) {
            self::syncStatut($f);
        }
    }

    public function deleted(Paiement $paiement): void
    {
        if ($f = $paiement->facture()->first()) {
            self::syncStatut($f);
        }
    }

    /**
     * Statut de la facture recalculé sur ses paiements reçus (sauf facture annulée). Une
     * facture de dossier compte les paiements de ses lignes ; une ligne met aussi à jour la
     * facture de son dossier. L'échéance suit la prochaine échéance à payer.
     *
     * @return array{0: string, 1: string} statut avant, statut après
     */
    public static function syncStatut(Facture $facture): array
    {
        $avant = (string) $facture->statut;
        if (in_array($avant, ['annule', 'annulee', 'brouillon'], true)) {
            return [$avant, $avant];
        }
        $paye = $facture->estGroupe() ? FactureDossier::paye($facture) : (float) $facture->paiements()->where('statut', 'recu')->sum('montant');
        $total = (float) $facture->montant_total;
        $apres = $paye <= 0 ? 'emis' : ($paye + 0.00001 >= $total ? 'paye_totalement' : 'paye_partiellement');
        if ($apres !== $avant) {
            $facture->forceFill(['statut' => $apres])->saveQuietly();
        }
        Echeancier::majEcheance($facture);
        if ($facture->groupe_id && ($g = Facture::find($facture->groupe_id))) {
            self::syncStatut($g);
        }
        return [$avant, $apres];
    }

    /** Client, lien et objet (réservation, demande de visa ou inscription) d'une facture. */
    public static function contexte(Facture $facture): array
    {
        $facture->loadMissing(['reservation.client', 'demandeVisa.client', 'inscription.client', 'inscription.depart.voyage', 'dossier.client']);
        $r = $facture->reservation;
        $v = $facture->demandeVisa;
        $i = $facture->inscription;
        $d = $facture->estGroupe() ? $facture->dossier : null;
        $c = $r?->client ?? $v?->client ?? $i?->client ?? $d?->client;
        $client = $c ? trim(($c->prenom ?? '') . ' ' . ($c->nom ?? '')) : null;
        $url = $r ? "/reservations/{$r->id}" : ($v ? "/visas/{$v->id}" : ($i ? "/inscriptions/{$i->id}" : ($d ? "/dossiers/{$d->id}" : "/factures?voir={$facture->id}")));
        $objet = $r ? $r->reference : ($v ? "Visa {$v->pays_destination}" : ($i ? $i->intitule() : ($d ? ($d->titre ?: "Dossier {$d->reference}") : null)));
        return [$client ?: null, $url, $objet];
    }

    private static function modeLabel(?string $mode): ?string
    {
        return [
            'especes' => 'Espèces', 'wave' => 'Wave', 'orange_money' => 'Orange Money', 'free_money' => 'Mixx by Yas',
            'virement' => 'Virement', 'carte' => 'Carte', 'cheque' => 'Chèque', 'avoir' => 'Avoir client',
        ][$mode] ?? null;
    }
}
