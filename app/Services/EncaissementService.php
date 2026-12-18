<?php

namespace App\Services;

use App\Models\ClientAvoir;
use App\Models\DemandeVisa;
use App\Models\DocumentSuivi;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Observers\PaiementObserver;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Toute entrée ou sortie d'argent sur une facture passe par ici, facture verrouillée :
 * jamais plus que le reste à payer, jamais sur une facture ou un dossier annulé, et un
 * double clic n'enregistre qu'un paiement. Sur la facture d'un dossier, le paiement est
 * réparti sur ses achats (voir FactureDossier) ; ses parts s'annulent et se confirment ensemble.
 *
 * Un versement peut être réglé en plusieurs modes (`modes`) : un paiement par mode, tous ou
 * aucun. Chacun se corrige et s'annule seul ; le reçu les réunit.
 */
class EncaissementService
{
    public const EPS = 0.01;
    private const DELAI_DOUBLE = 30;

    public static function encaisser(Facture $facture, array $d, ?int $userId): Paiement
    {
        if (! empty($d['modes'])) {
            return DB::transaction(function () use ($facture, $d, $userId) {
                $f = self::verrou($facture);
                // Le total d'abord : un chèque en attente ne réduit pas encore le reste
                self::verifierReste($f, self::totalModes($d));

                return self::enPlusieursModes($f, $d, fn (array $ligne) => self::encaisser($f->fresh(), $ligne, $userId));
            });
        }
        if ($facture->estGroupe()) {
            return FactureDossier::encaisser($facture, $d, $userId);
        }

        return DB::transaction(function () use ($facture, $d, $userId) {
            $f = self::verrou($facture);
            self::verifierOuverte($f);
            $montant = round((float) $d['montant'], 2);
            $statut = $d['statut'] ?? 'recu';
            self::verifierReste($f, $montant);
            self::refuserDouble($f->id, $montant, $d['mode_paiement'], $d['reference'] ?? null);
            if ($f->statut === 'brouillon') {
                $f->update(['statut' => 'emis']);
            }
            $p = $f->paiements()->create([
                'montant' => $montant, 'mode_paiement' => $d['mode_paiement'], 'reference' => ($d['reference'] ?? null) ?: null,
                'statut' => $statut, 'date_paiement' => ($d['date_paiement'] ?? null) ?: now()->toDateString(), 'notes' => ($d['notes'] ?? null) ?: null,
            ] + self::lienVersement($d));
            if ($p->mode_paiement === Paiement::MODE_AVOIR && $statut === 'recu') {
                AvoirService::consumeForFacture($f, $montant, $userId, $p->id);
            }

            return $p;
        });
    }

    /** Montant d'un versement réglé en plusieurs modes. */
    public static function totalModes(array $d): float
    {
        return round(array_sum(array_map(fn ($m) => (float) $m['montant'], $d['modes'])), 2);
    }

    /** Colonne qui relie les modes d'un même versement ; rien pour un paiement simple. */
    public static function lienVersement(array $d): array
    {
        return empty($d['versement']) ? [] : ['versement' => $d['versement']];
    }

    /**
     * Enregistre chaque mode avec $payer, puis prévient l'équipe une seule fois, pour le
     * total reçu. À appeler dans une transaction : un mode refusé annule tous les autres.
     */
    public static function enPlusieursModes(Facture $f, array $d, callable $payer): Paiement
    {
        $commun = array_intersect_key($d, array_flip(['date_paiement', 'notes']));
        $lien = count($d['modes']) > 1 ? ['versement' => (string) Str::uuid()] : [];
        // Achat regroupé : le client ne connaît que la facture de son dossier
        $vue = $f->groupe_id ? (Facture::find($f->groupe_id) ?? $f) : $f;
        $avant = (string) $vue->statut;

        $silence = PaiementObserver::$silencieux;
        PaiementObserver::$silencieux = true;
        try {
            $lignes = collect($d['modes'])->map(fn (array $m) => $payer([
                'montant' => $m['montant'], 'mode_paiement' => $m['mode_paiement'], 'reference' => $m['reference'] ?? null,
                // L'avoir est déjà chez l'agence : il n'est jamais « en attente »
                'statut' => $m['mode_paiement'] === Paiement::MODE_AVOIR ? 'recu' : (($m['statut'] ?? $d['statut'] ?? null) ?: 'recu'),
            ] + $commun + $lien));
        } finally {
            PaiementObserver::$silencieux = $silence;
        }

        $recues = $lignes->where('statut', 'recu')->values();
        if (! $silence && $recues->isNotEmpty()) {
            PaiementObserver::notifierPaiement($vue, round((float) $recues->sum('montant'), 2), $recues->pluck('mode_paiement')->unique()->all(),
                $recues->first()->id, $avant, (string) $vue->fresh()->statut, $vue->id !== $f->id ? $f : null);
        }

        return self::versement($recues->first() ?? $lignes->first())[0];
    }

    /**
     * Le versement entier auquel appartient ce paiement, pour le reçu : son total reçu, et
     * le détail par mode quand il y en a plusieurs.
     *
     * @return array{0: Paiement, 1: array<int, array{mode: string, montant: float, reference: ?string}>}
     */
    public static function versement(Paiement $p): array
    {
        $lignes = $p->versement && $p->statut === 'recu'
            ? Paiement::where('versement', $p->versement)->where('statut', 'recu')->orderBy('id')->get() : collect();
        $modes = $lignes->groupBy(fn (Paiement $x) => $x->lot ?: 'p' . $x->id)->map(fn ($parts) => [
            'mode' => $parts->first()->mode_paiement, 'montant' => round((float) $parts->sum('montant'), 2), 'reference' => $parts->first()->reference,
        ])->values();
        if ($modes->count() < 2) {
            return [FactureDossier::avecMontantDuLot($p), []];
        }
        $vue = clone $lignes->first();
        $vue->montant = round((float) $lignes->sum('montant'), 2);

        return [$vue, $modes->all()];
    }

    public static function modifier(Paiement $paiement, array $d, ?int $userId): Paiement
    {
        if ($paiement->lot) {
            return self::modifierLot($paiement, $d, $userId);
        }

        return DB::transaction(function () use ($paiement, $d, $userId) {
            $f = self::verrou($paiement->facture);
            self::verifierOuverte($f);
            $p = Paiement::whereKey($paiement->id)->lockForUpdate()->firstOrFail();
            self::proteger($p);
            if ($p->statut === 'annule') {
                self::refus('Ce paiement est annulé : il ne se modifie plus.');
            }
            $apres = ($d['statut'] ?? null) ?: $p->statut;
            if ($apres === 'annule') {
                return self::annulerLigne($p, $d['motif'] ?? null, $userId);
            }
            if (in_array($apres, ['recu', 'en_attente'], true)) {
                self::verifierReste($f, (float) ($d['montant'] ?? $p->montant), $p->id);
            }
            $p->update(array_filter($d, fn ($v, $k) => in_array($k, ['montant', 'mode_paiement', 'reference', 'statut', 'date_paiement', 'notes'], true)
                && ! ($v === null && in_array($k, ['montant', 'mode_paiement', 'statut', 'date_paiement'], true)), ARRAY_FILTER_USE_BOTH));
            AvoirService::syncForPaiement($p, $userId);

            return $p->fresh();
        });
    }

    /** Un paiement ne s'efface pas : il est annulé, avec son motif, et l'avoir utilisé est rendu. */
    public static function annuler(Paiement $paiement, ?string $motif, ?int $userId): Paiement
    {
        return DB::transaction(function () use ($paiement, $motif, $userId) {
            // Un paiement réparti sur les achats d'un dossier s'annule en entier
            $parts = FactureDossier::parts($paiement);
            foreach ($parts as $part) {
                self::verrou($part->facture);
            }
            $lignes = Paiement::whereIn('id', $parts->pluck('id'))->lockForUpdate()->orderBy('id')->get();
            if ($lignes->every(fn (Paiement $p) => $p->statut === 'annule')) {
                self::refus('Ce paiement est déjà annulé.');
            }
            $lignes->each(fn (Paiement $p) => self::proteger($p));
            foreach ($lignes->where('statut', '!=', 'annule') as $p) {
                self::annulerLigne($p, $motif, $userId);
            }

            return FactureDossier::avecMontantDuLot(Paiement::findOrFail($paiement->id));
        });
    }

    /**
     * Un paiement réparti : sa date, sa référence, sa note et son état (en attente, reçu)
     * changent sur toutes ses parts. Son montant et son mode ne se corrigent pas : on
     * l'annule et on l'encaisse à nouveau.
     */
    private static function modifierLot(Paiement $paiement, array $d, ?int $userId): Paiement
    {
        return DB::transaction(function () use ($paiement, $d, $userId) {
            $parts = FactureDossier::parts($paiement);
            foreach ($parts as $part) {
                self::verifierOuverte(self::verrou($part->facture));
            }
            $lignes = Paiement::whereIn('id', $parts->pluck('id'))->lockForUpdate()->orderBy('id')->get();
            $vue = FactureDossier::avecMontantDuLot($lignes->first());
            if ($lignes->contains(fn (Paiement $p) => $p->statut === 'annule')) {
                self::refus('Ce paiement est annulé : il ne se modifie plus.');
            }
            $lignes->each(fn (Paiement $p) => self::proteger($p));
            $apres = ($d['statut'] ?? null) ?: $lignes->first()->statut;
            if ($apres === 'annule') {
                foreach ($lignes as $p) {
                    self::annulerLigne($p, $d['motif'] ?? null, $userId);
                }

                return FactureDossier::avecMontantDuLot($paiement->fresh());
            }
            $montantChange = isset($d['montant']) && abs(round((float) $d['montant'], 2) - (float) $vue->montant) > self::EPS;
            $modeChange = isset($d['mode_paiement']) && $d['mode_paiement'] !== $vue->mode_paiement;
            if ($montantChange || $modeChange) {
                self::refus("Ce paiement a été réparti sur les achats du dossier : son montant et son mode ne se corrigent pas. Annulez-le puis encaissez le bon montant.");
            }
            foreach ($lignes as $p) {
                if ($apres === 'recu' && $p->statut !== 'recu') {
                    self::verifierReste($p->facture, (float) $p->montant, $p->id);
                }
                $p->update(array_filter($d, fn ($v, $k) => in_array($k, ['reference', 'statut', 'date_paiement', 'notes'], true)
                    && ! ($v === null && in_array($k, ['statut', 'date_paiement'], true)), ARRAY_FILTER_USE_BOTH));
                AvoirService::syncForPaiement($p, $userId);
            }

            return FactureDossier::avecMontantDuLot($paiement->fresh());
        });
    }

    private static function annulerLigne(Paiement $p, ?string $motif, ?int $userId): Paiement
    {
        $p->update(['statut' => 'annule', 'motif_annulation' => $motif, 'annule_le' => now(), 'annule_par' => $userId]);
        AvoirService::syncForPaiement($p, $userId);
        // La preuve envoyée par le client redevient à vérifier
        DocumentSuivi::where('paiement_id', $p->id)->update(['statut' => DocumentSuivi::EN_VERIFICATION, 'paiement_id' => null, 'traite_le' => null, 'traite_par' => null]);

        return $p->fresh();
    }

    /** Rend de l'argent au client : paiement négatif sur la facture, et avoir si demandé. */
    public static function rendre(Facture $f, float $montant, string $retour, ?string $mode, ?int $userId, string $note): ?ClientAvoir
    {
        $montant = round($montant, 2);
        if ($retour === 'remboursement' && (! $mode || $mode === Paiement::MODE_AVOIR)) {
            self::refus('Choisissez le mode de remboursement.');
        }
        $clientId = $f->clientId();
        if ($retour === 'avoir' && ! $clientId) {
            self::refus("Aucun client n'est rattaché à ce dossier : choisissez un remboursement.");
        }
        $p = $f->paiements()->create([
            'montant' => -$montant, 'mode_paiement' => $retour === 'avoir' ? Paiement::MODE_AVOIR : $mode,
            'date_paiement' => now()->toDateString(), 'statut' => 'recu',
            'notes' => ($retour === 'avoir' ? 'Mise en avoir. ' : 'Remboursement au client. ') . $note,
        ]);
        if ($retour !== 'avoir') {
            return null;
        }
        $a = ClientAvoir::create([
            'client_id' => $clientId, 'user_id' => $userId, 'facture_id' => $f->id, 'paiement_id' => $p->id,
            'type' => 'depot', 'montant' => $montant, 'solde_apres' => 0,
            'reference' => 'AV-ANN-' . now()->format('ymd') . '-' . strtoupper(substr(uniqid(), -4)),
            'notes' => $note, 'date_avoir' => now()->toDateString(),
        ]);
        AvoirService::recomputeChain((int) $clientId);

        return $a;
    }

    /** Encaissé net d'une facture (paiements reçus moins ce qui a été rendu), lignes comprises pour une facture de dossier. */
    public static function paye(Facture $f, ?int $sauf = null): float
    {
        return round((float) Paiement::whereIn('facture_id', FactureDossier::ids($f))->where('statut', 'recu')
            ->when($sauf, fn ($q) => $q->whereKeyNot($sauf))->lockForUpdate()->get(['id', 'montant'])->sum('montant'), 2);
    }

    public static function verifierReste(Facture $f, float $montant, ?int $sauf = null): void
    {
        $reste = max(0, round((float) $f->montant_total - self::paye($f, $sauf), 2));
        if ($montant > $reste + self::EPS) {
            self::refus($reste <= self::EPS ? 'Cette facture est déjà soldée.' : 'Ce montant dépasse le reste à payer (' . self::money($reste) . ').',
                ['code' => 'trop_percu', 'reste' => $reste]);
        }
    }

    public static function refuserDouble(int $factureId, float $montant, string $mode, ?string $reference): void
    {
        $double = Paiement::where('facture_id', $factureId)->where('montant', $montant)->where('mode_paiement', $mode)
            ->where('reference', $reference ?: null)->where('statut', '!=', 'annule')
            ->where('created_at', '>=', now()->subSeconds(self::DELAI_DOUBLE))->lockForUpdate()->exists();
        if ($double) {
            self::refus("Ce paiement vient déjà d'être enregistré. Si c'est bien un second versement identique, attendez une minute ou indiquez sa référence.", ['code' => 'paiement_identique']);
        }
    }

    public static function verrou(?Facture $facture): Facture
    {
        $f = $facture ? Facture::whereKey($facture->id)->lockForUpdate()->first() : null;

        return $f ?? self::refus("Cette facture n'existe plus.");
    }

    private static function verifierOuverte(Facture $f): void
    {
        if ($f->statut === 'annule') {
            self::refus('Cette facture est annulée.');
        }
        $annule = $f->reservation?->statut === Reservation::STATUT_ANNULE || $f->demandeVisa?->statut === DemandeVisa::STATUT_ANNULE;
        if ($annule && $f->nature !== Facture::PENALITE) {
            self::refus("Ce dossier est annulé : rien ne peut être encaissé dessus.");
        }
        if ($f->inscription?->statut === \App\Models\Inscription::ATTENTE) {
            self::refus("Ce client est en liste d'attente : confirmez sa place avant d'encaisser.");
        }
    }

    private static function proteger(Paiement $p): void
    {
        InscriptionService::protegerPaiement($p);
    }

    public static function money(float $v): string
    {
        return number_format($v, 0, ',', ' ') . ' XOF';
    }

    public static function refus(string $message, array $plus = []): never
    {
        throw new HttpResponseException(response()->json(['message' => $message] + $plus, 422));
    }
}
