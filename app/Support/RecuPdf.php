<?php

namespace App\Support;

use App\Models\Agency;
use App\Models\ClientAvoir;
use App\Models\Facture;
use App\Models\Paiement;
use App\Observers\PaiementObserver;
use App\Services\FactureDossier;
use App\Services\SuiviClient;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Carbon\Carbon;

/**
 * Tous les reçus de l'agence, sur le modèle de son carnet « Avis de recette » (choisi le
 * 2026-12-18) : paiement, remboursement, dépôt ou utilisation d'avoir. Toujours avec un cachet.
 */
final class RecuPdf
{
    /**
     * @param array<int, array{mode: string, montant: float, reference: ?string}> $modes vide si un seul mode
     * @param array{total: float, paye: float, reste: float} $reglement
     */
    public static function paiement(Paiement $p, Facture $f, array $modes, array $reglement, ?string $dossier = null): Document
    {
        return self::document($p->agency_id, self::donneesPaiement($p, $f, $modes, $reglement, $dossier));
    }

    public static function avoir(ClientAvoir $a): Document
    {
        return self::document($a->agency_id, self::donneesAvoir($a));
    }

    /** Contenu du reçu d'un paiement, ou d'un remboursement (montant négatif). */
    public static function donneesPaiement(Paiement $p, Facture $f, array $modes, array $reglement, ?string $dossier = null): array
    {
        $montant = abs((float) $p->montant);
        $rendu = (float) $p->montant < 0;
        $miseEnAvoir = $rendu && $p->mode_paiement === Paiement::MODE_AVOIR;
        $solde = $reglement['reste'] <= 0.5;
        // Tout payé en une fois : « Règlement ». Sinon « Acompte », puis « Solde » pour le dernier versement
        $nature = match (true) {
            $miseEnAvoir => 'Mise en avoir', $rendu => 'Remboursement',
            ! $solde => 'Acompte', $montant >= $reglement['total'] - 0.5 => 'Règlement', default => 'Solde',
        };

        return [
            'titre'     => $rendu ? ($miseEnAvoir ? 'AVIS DE MISE EN AVOIR' : 'AVIS DE REMBOURSEMENT') : 'AVIS DE RECETTE',
            'numero'    => str_pad((string) $p->id, 5, '0', STR_PAD_LEFT),
            'date'      => Carbon::parse($p->date_paiement ?? $p->created_at)->format('d-m-Y'),
            'client'    => [$rendu ? 'Rendu à' : 'Reçu de', PaiementObserver::contexte($f)[0] ?: '—'],
            'montant'   => $montant,
            'objet'     => [$rendu ? 'Motif' : 'En règlement de', $nature . ', ' . self::objet($f)],
            'modes'     => $modes ?: [['mode' => (string) $p->mode_paiement, 'montant' => $montant, 'reference' => $p->reference]],
            'pieces'    => array_filter([
                'Facture N°' => $f->numero,
                'Dossier N°' => $dossier ?? $f->reservation?->reference ?? $f->demandeVisa?->reference ?? $f->inscription?->reference ?? $f->dossier?->reference,
            ]),
            'encaisseur' => self::nom($p->user),
            'a_signer'  => $rendu && ! $miseEnAvoir,
            'colonnes'  => [
                [$rendu ? 'Sortie' : 'Caisse', $rendu ? 'rendu ce jour' : 'reçu ce jour', $montant],
                ['Crédit', 'reste à payer', $reglement['reste']],
                ['Montants', 'total du dossier', $reglement['total']],
            ],
        ];
    }

    /** Dépôt d'avance, remboursement d'un avoir, ou avoir utilisé. */
    public static function donneesAvoir(ClientAvoir $a): array
    {
        $a->loadMissing(['client', 'user:id,nom,prenom', 'facture:id,numero']);
        $depot = $a->type === 'depot';
        $rendu = ! $depot && str_starts_with((string) $a->reference, 'AV-RMB');
        $montant = (float) $a->montant;
        // « Remboursement au client (Wave). Voyage annulé » : le mode est écrit dans la note
        preg_match('/^Remboursement au client(?: \(([^)]+)\))?\.\s*(.*)$/su', (string) $a->notes, $n);
        $note = trim($rendu && $n ? $n[2] : (string) $a->notes);

        return [
            'titre'     => $depot ? 'AVIS DE RECETTE' : ($rendu ? 'AVIS DE REMBOURSEMENT' : "UTILISATION D'AVOIR"),
            'numero'    => 'A' . str_pad((string) $a->id, 5, '0', STR_PAD_LEFT),
            'date'      => Carbon::parse($a->date_avoir ?? $a->created_at)->format('d-m-Y'),
            'client'    => [$depot ? 'Reçu de' : ($rendu ? 'Rendu à' : 'Client'), SuiviClient::nom($a->client) ?: '—'],
            'montant'   => $montant,
            'objet'     => [$depot ? 'En règlement de' : 'Motif', implode(', ', array_filter([
                $depot ? "Dépôt sur le compte d'avoir" : ($rendu ? "Avoir rendu au client" : "Avoir utilisé" . ($a->facture ? " sur la facture {$a->facture->numero}" : '')),
                $note ?: null,
            ]))],
            'modes'     => $rendu && ! empty($n[1]) ? [['mode' => mb_strtoupper(mb_substr($n[1], 0, 1)) . mb_substr($n[1], 1), 'montant' => $montant, 'reference' => null]] : [],
            'pieces'    => array_filter(['Référence' => $a->reference, 'Facture N°' => $a->facture?->numero]),
            'encaisseur' => self::nom($a->user),
            'a_signer'  => $rendu,
            'colonnes'  => [
                [$depot ? 'Caisse' : 'Sortie', $depot ? 'reçu ce jour' : ($rendu ? 'rendu ce jour' : 'utilisé ce jour'), $montant],
                ['Avoir', "après l'opération", (float) $a->solde_apres],
                ['Avoir', 'à ce jour', ClientAvoir::soldeForClient((int) $a->client_id)],
            ],
        ];
    }

    /** Vue remplie ; le cachet enregistré par l'agence, sinon un cachet rond à son nom. */
    public static function variables(?Agency $agency, array $recu): array
    {
        return [
            'r' => $recu, 'agency' => $agency, 'logoPath' => $agency?->logoFilePath(),
            'cachet' => $agency?->cachetFilePath() ?? ($agency ? CachetRond::image($agency) : null),
        ];
    }

    private static function document(?int $agencyId, array $recu): Document
    {
        return Pdf::loadView('pdf.recu', self::variables(Agency::find($agencyId), $recu))->setPaper('a5', 'landscape');
    }

    private static function objet(Facture $f): string
    {
        return $f->estGroupe() ? ($f->dossier?->titre ?: 'Dossier ' . ($f->dossier?->reference ?? $f->numero)) : (string) FactureDossier::decrire($f)[3];
    }

    private static function nom($u): ?string
    {
        return $u ? (trim(($u->prenom ?? '') . ' ' . ($u->nom ?? '')) ?: null) : null;
    }
}
