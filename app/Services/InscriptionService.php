<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\ClientAvoir;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\VoyageDepart;
use App\Models\VoyageTarif;
use App\Observers\PaiementObserver;
use App\Support\VoyageReglages;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Règles du module Voyages. Toute écriture passe par ici :
 *
 *  - places : l'agence puis le départ sont verrouillés, et les places occupées sont
 *    recomptées sous verrou. Deux inscriptions simultanées ne prennent pas la même place ;
 *  - prix : lu côté serveur dans les tarifs, puis figé dans les lignes ;
 *  - facture : une seule par inscription, son montant suit « montant_du » ;
 *  - argent rendu : un paiement NÉGATIF sur la facture (remboursement ou transfert en
 *    avoir), pour que l'encaissé et le reste dû restent justes partout ;
 *  - rien de payé ne s'efface : on annule.
 */
class InscriptionService
{
    private const EPS = 0.005;

    // ── Inscrire ─────────────────────────────────────────────────────────────

    /**
     * @param array $data depart_id, client_id, lignes[{tarif_id, quantite}], remise, notes,
     *                    voyageurs[], liste_attente, cle, acompte{montant, mode_paiement, reference} ou acompte{modes[]}
     */
    public static function creer(array $data, int $agencyId, ?int $userId): Inscription
    {
        [$ins, $nouvelle] = self::transaction(function () use ($data, $agencyId, $userId) {
            self::verrouAgence($agencyId);

            // Double clic ou réseau lent : la même demande rend la même inscription
            if (! empty($data['cle']) && ($deja = Inscription::where('cle', $data['cle'])->lockForUpdate()->first())) {
                return [$deja, false];
            }

            $depart = self::verrouDepart((int) $data['depart_id']);
            self::verifierOuvert($depart);

            $lignes = self::nouvellesLignes($depart, $data['lignes']);
            $places = self::places($lignes);
            $attente = ! self::aLaPlace($depart, $places);
            if ($attente && empty($data['liste_attente'])) {
                self::complet($depart, $places);
            }
            [$total, $remise] = self::total($lignes, (float) ($data['remise'] ?? 0));

            $ins = Inscription::create([
                'depart_id'     => $depart->id,
                'client_id'     => $data['client_id'],
                'reference'     => self::reference($agencyId),
                'cle'           => $data['cle'] ?? null,
                'statut'        => $attente ? Inscription::ATTENTE : Inscription::INSCRIT,
                'nb_places'     => $places,
                'remise'        => $remise,
                'montant_total' => $total,
                'montant_du'    => $attente ? 0 : $total,
                'notes'         => $data['notes'] ?? null,
                'created_by'    => $userId,
                'place_gardee_jusqu_au' => $attente ? null : self::limitePlace($agencyId),
            ]);
            $ins->lignes()->createMany($lignes);
            self::syncVoyageurs($ins, $data['voyageurs'] ?? []);
            self::facturer($ins);

            if (! $attente && (! empty($data['acompte']['montant']) || ! empty($data['acompte']['modes']))) {
                self::payer($ins, $data['acompte'], $userId);
            }

            return [$ins, true];
        });

        if ($nouvelle) {
            $ins->load('client', 'depart.voyage');
            NotificationService::notifyAll(
                type:  'inscription_created',
                title: ($ins->statut === Inscription::ATTENTE ? "En liste d'attente : " : 'Nouvelle inscription : ') . NotificationService::nom($ins->client),
                body:  NotificationService::phrases(
                    implode(', ', array_filter([$ins->intitule(), NotificationService::pluriel((int) $ins->nb_places, 'place')])),
                    $ins->statut === Inscription::ATTENTE ? 'Le départ est complet : vous serez prévenu si une place se libère' : null,
                    "Référence {$ins->reference}",
                ),
                url:   "/inscriptions/{$ins->id}",
                data:  ['inscription_id' => $ins->id],
            );
        }

        return $ins;
    }

    /**
     * Modifier : les lignes déjà enregistrées gardent leur prix, les nouvelles prennent
     * le prix du jour. Si le total passe sous l'encaissé, la différence devient un avoir
     * (avec l'accord explicite `avoir_confirme`).
     */
    public static function modifier(Inscription $i, array $data, ?int $userId): Inscription
    {
        $libere = false;
        self::transaction(function () use ($i, $data, $userId, &$libere) {
            $depart = self::verrouDepart((int) $i->depart_id);
            $ins = self::verrouInscription($i->id);
            if ($ins->statut === Inscription::ANNULEE) {
                self::refus('Cette inscription est annulée : elle ne peut plus être modifiée.');
            }

            if (isset($data['lignes'])) {
                if ($depart->statut === VoyageDepart::ANNULE) {
                    self::refus('Ce départ est annulé : reportez ou annulez cette inscription.');
                }
                $lignes = self::lignesModifiees($ins, $depart, $data['lignes']);
                $places = self::places($lignes);
                if ($ins->statut === Inscription::INSCRIT && $places > $ins->nb_places && ! self::aLaPlace($depart, $places, $ins->id)) {
                    self::complet($depart, $places, $ins->id);
                }
                $libere = $ins->statut === Inscription::INSCRIT && $places < $ins->nb_places;
                $ins->lignes()->delete();
                $ins->lignes()->createMany($lignes);
                $ins->nb_places = $places;
            }
            if (isset($data['lignes']) || array_key_exists('remise', $data)) {
                [$total, $remise] = self::total($ins->lignes()->get()->toArray(), (float) ($data['remise'] ?? $ins->remise));
                $ins->remise = $remise;
                $ins->montant_total = $total;
                $ins->montant_du = $ins->statut === Inscription::INSCRIT ? $total : 0;
            }
            if (array_key_exists('notes', $data)) {
                $ins->notes = $data['notes'];
            }
            $ins->save();
            if (isset($data['voyageurs'])) {
                self::syncVoyageurs($ins, $data['voyageurs']);
            }

            $trop = self::paye($ins, true) - $ins->montant_du;
            if ($ins->statut === Inscription::INSCRIT && $trop > self::EPS) {
                if (empty($data['avoir_confirme'])) {
                    self::refus('Le client a déjà payé plus que le nouveau montant : confirmez la mise en avoir de ' . self::money($trop) . '.', [
                        'code' => 'trop_percu', 'montant' => round($trop, 2),
                    ]);
                }
                self::rendre($ins, $trop, 'avoir', null, $userId, "Trop-perçu de l'inscription {$ins->reference}");
            }
            self::facturer($ins);
        });

        if ($libere) {
            self::prevenirListeAttente($i->fresh());
        }

        return $i->fresh();
    }

    /** Liste d'attente vers inscrit, quand une place est disponible. */
    public static function confirmer(Inscription $i): Inscription
    {
        self::transaction(function () use ($i) {
            self::verrouAgence((int) $i->agency_id);
            $depart = self::verrouDepart((int) $i->depart_id);
            $ins = self::verrouInscription($i->id);
            if ($ins->statut !== Inscription::ATTENTE) {
                self::refus("Cette inscription n'est plus en liste d'attente.");
            }
            self::verifierOuvert($depart, false);
            if (! self::aLaPlace($depart, $ins->nb_places)) {
                self::complet($depart, $ins->nb_places);
            }
            $ins->update([
                'statut' => Inscription::INSCRIT, 'montant_du' => $ins->montant_total,
                'place_gardee_jusqu_au' => self::limitePlace((int) $ins->agency_id), 'alerte_place_le' => null,
            ]);
            self::facturer($ins);
        });

        return $i->fresh();
    }

    /** Reporter sur un autre départ : le prix convenu ne change pas. */
    public static function deplacer(Inscription $i, int $departId): Inscription
    {
        if ($departId === (int) $i->depart_id) {
            self::refus('Cette inscription est déjà sur ce départ.');
        }
        $ancien = (int) $i->depart_id;
        self::transaction(function () use ($i, $departId, $ancien) {
            // Toujours dans le même ordre : deux reports croisés ne se bloquent pas
            $departs = collect([$ancien, $departId])->sort()->mapWithKeys(fn ($id) => [$id => self::verrouDepart($id)]);
            $ins = self::verrouInscription($i->id);
            if ($ins->statut === Inscription::ANNULEE) {
                self::refus('Cette inscription est annulée.');
            }
            $cible = $departs[$departId];
            self::verifierOuvert($cible, false);
            if ($ins->statut === Inscription::INSCRIT && ! self::aLaPlace($cible, $ins->nb_places)) {
                self::complet($cible, $ins->nb_places);
            }
            $ins->update(['depart_id' => $departId]);
            PrestationsDepart::suivreInscription($ins, $departId);
        });
        self::prevenirListeAttente($i, $ancien);

        return $i->fresh();
    }

    /**
     * Annuler : la place est libérée, la pénalité reste due, et le reste de ce qui a été
     * payé est mis en avoir ou remboursé.
     *
     * @param array $data motif, penalite, retour (avoir|remboursement), mode_remboursement
     */
    public static function annuler(Inscription $i, array $data, ?int $userId): Inscription
    {
        self::transaction(function () use ($i, $data, $userId) {
            self::verrouDepart((int) $i->depart_id);
            $ins = self::verrouInscription($i->id);
            if ($ins->statut === Inscription::ANNULEE) {
                self::refus('Cette inscription est déjà annulée.');
            }
            $penalite = $ins->statut === Inscription::INSCRIT ? round((float) ($data['penalite'] ?? 0), 2) : 0.0;
            if ($penalite > $ins->montant_total + self::EPS) {
                self::refus("La pénalité ne peut pas dépasser le prix de l'inscription.");
            }
            $aRendre = round(self::paye($ins, true) - $penalite, 2);

            $ins->update([
                'statut' => Inscription::ANNULEE, 'penalite' => $penalite, 'montant_du' => $penalite,
                'annulee_le' => now(), 'motif_annulation' => $data['motif'] ?? null, 'place_gardee_jusqu_au' => null,
            ]);
            if ($aRendre > self::EPS) {
                $retour = $data['retour'] ?? null;
                if (! in_array($retour, ['avoir', 'remboursement'], true)) {
                    self::refus('Indiquez comment rendre ' . self::money($aRendre) . ' au client : avoir ou remboursement.', [
                        'code' => 'retour_requis', 'montant' => $aRendre,
                    ]);
                }
                self::rendre($ins, $aRendre, $retour, $data['mode_remboursement'] ?? null, $userId, "Annulation de l'inscription {$ins->reference}");
            }
            self::facturer($ins);
        });

        $i = $i->fresh(['client', 'depart.voyage']);
        // Voyage sur mesure sans plus personne : ses coûts prévus et impayés disparaissent
        if ($i->depart?->voyage?->sur_mesure && ! $i->depart->inscriptions()->where('statut', '!=', Inscription::ANNULEE)->exists()) {
            CotationDepenseService::retirerImpayeesDuDepart((int) $i->agency_id, (int) $i->depart_id);
        }
        NotificationService::notifyAll(
            type:  'inscription_cancelled',
            title: 'Inscription annulée : ' . NotificationService::nom($i->client),
            body:  NotificationService::phrases(
                implode(', ', array_filter([$i->intitule(), NotificationService::pluriel((int) $i->nb_places, 'place')])),
                $i->motif_annulation ? "Motif : {$i->motif_annulation}" : null,
                "Référence {$i->reference}",
            ),
            url:   "/inscriptions/{$i->id}",
            data:  ['inscription_id' => $i->id],
        );
        self::prevenirListeAttente($i);

        return $i;
    }

    /** Encaisser, sans dépasser le reste dû. */
    public static function encaisser(Inscription $i, array $data, ?int $userId): Paiement
    {
        return self::transaction(function () use ($i, $data, $userId) {
            $ins = self::verrouInscription($i->id);
            if ($ins->statut === Inscription::ATTENTE) {
                self::refus("Ce client est en liste d'attente : confirmez sa place avant d'encaisser.");
            }

            return self::payer($ins, $data, $userId);
        });
    }

    /** Vérifie qu'un paiement saisi depuis la facture ne dépasse pas le reste dû de l'inscription. */
    public static function verifierPaiement(Facture $facture, float $montant, ?int $saufPaiement = null): void
    {
        $f = Facture::whereKey($facture->id)->lockForUpdate()->first();
        $deja = (float) Paiement::where('facture_id', $f->id)->where('statut', 'recu')
            ->when($saufPaiement, fn ($q) => $q->whereKeyNot($saufPaiement))->sum('montant');
        $reste = round((float) $f->montant_total - $deja, 2);
        if ($montant > $reste + self::EPS) {
            self::refus('Ce montant dépasse le reste à payer (' . self::money(max(0, $reste)) . ').');
        }
    }

    /** Un paiement déjà rendu en partie ne peut plus être modifié ni supprimé. */
    public static function protegerPaiement(Paiement $p): void
    {
        if ((float) $p->montant < 0) {
            self::refus("Cette ligne est un remboursement ou une mise en avoir : elle ne peut pas être modifiée.");
        }
        if (Paiement::where('facture_id', $p->facture_id)->where('montant', '<', 0)->exists()) {
            self::refus("Une partie de ce qui a été payé a déjà été rendue au client : ce paiement ne peut plus être modifié ni supprimé.");
        }
    }

    // ── Facture et argent ────────────────────────────────────────────────────

    /** Facture unique de l'inscription ; son montant suit toujours le montant dû. */
    public static function facturer(Inscription $ins): ?Facture
    {
        $facture = Facture::where('inscription_id', $ins->id)->lockForUpdate()->first();
        if (! $facture) {
            if ($ins->statut !== Inscription::INSCRIT) {
                return null;
            }
            $facture = $ins->factures()->create([
                'agency_id' => $ins->agency_id, 'numero' => Facture::generateNumero($ins->agency_id), 'date_facture' => now()->toDateString(),
                'montant_sous_total' => $ins->montant_du, 'montant_taxes' => 0, 'montant_total' => $ins->montant_du, 'statut' => 'emis',
            ]);
            // Paiement en plusieurs fois : le plan du départ, que l'agent ajuste ensuite pour ce client
            if ($ins->depart) {
                Echeancier::appliquerPlan($facture, $ins->depart);
            }
        }
        if (abs((float) $facture->montant_total - $ins->montant_du) > self::EPS) {
            $facture->update(['montant_sous_total' => $ins->montant_du, 'montant_taxes' => 0, 'montant_total' => $ins->montant_du]);
        }
        $vide = $ins->statut !== Inscription::INSCRIT && $ins->montant_du <= self::EPS;
        if ($vide && $facture->statut !== 'annule') {
            $facture->update(['statut' => 'annule']);
        } elseif (! $vide && $facture->statut === 'annule') {
            $facture->update(['statut' => 'emis']);
        }
        PaiementObserver::syncStatut($facture);

        return $facture;
    }

    /** Encaissé net (paiements reçus moins ce qui a été rendu). */
    public static function paye(Inscription $ins, bool $verrou = false): float
    {
        $ids = Facture::where('inscription_id', $ins->id)->when($verrou, fn ($q) => $q->lockForUpdate())->pluck('id');

        return round((float) Paiement::whereIn('facture_id', $ids)->where('statut', 'recu')
            ->when($verrou, fn ($q) => $q->lockForUpdate())->get(['id', 'montant'])->sum('montant'), 2);
    }

    private static function payer(Inscription $ins, array $data, ?int $userId): Paiement
    {
        $plusieurs = ! empty($data['modes']);
        $montant = $plusieurs ? EncaissementService::totalModes($data) : round((float) $data['montant'], 2);
        $reste = round($ins->montant_du - self::paye($ins, true), 2);
        if ($montant > $reste + self::EPS) {
            self::refus('Ce montant dépasse le reste à payer (' . self::money(max(0, $reste)) . ').');
        }
        $facture = self::facturer($ins);
        if ($plusieurs) {
            return EncaissementService::enPlusieursModes($facture, $data, fn (array $ligne) => self::payer($ins, $ligne, $userId));
        }
        EncaissementService::refuserDouble($facture->id, $montant, $data['mode_paiement'], $data['reference'] ?? null);
        $paiement = $facture->paiements()->create([
            'montant' => $montant, 'mode_paiement' => $data['mode_paiement'], 'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null, 'date_paiement' => $data['date_paiement'] ?? now()->toDateString(), 'statut' => 'recu',
        ] + EncaissementService::lienVersement($data));
        if ($data['mode_paiement'] === Paiement::MODE_AVOIR) {
            AvoirService::consumeForFacture($facture, $montant, $userId, $paiement->id);
        }

        return $paiement;
    }

    /** Rend de l'argent au client : paiement négatif sur la facture, et avoir si demandé. */
    private static function rendre(Inscription $ins, float $montant, string $retour, ?string $mode, ?int $userId, string $note): void
    {
        $montant = round($montant, 2);
        $facture = Facture::where('inscription_id', $ins->id)->lockForUpdate()->firstOrFail();
        if ($retour === 'remboursement' && (! $mode || $mode === Paiement::MODE_AVOIR)) {
            self::refus('Choisissez le mode de remboursement.');
        }
        $p = $facture->paiements()->create([
            'montant' => -$montant, 'mode_paiement' => $retour === 'avoir' ? Paiement::MODE_AVOIR : $mode,
            'date_paiement' => now()->toDateString(), 'statut' => 'recu',
            'notes' => ($retour === 'avoir' ? 'Mise en avoir. ' : 'Remboursement au client. ') . $note,
        ]);
        if ($retour === 'avoir') {
            ClientAvoir::create([
                'client_id' => $ins->client_id, 'user_id' => $userId, 'facture_id' => $facture->id, 'paiement_id' => $p->id,
                'type' => 'depot', 'montant' => $montant, 'solde_apres' => 0,
                'reference' => 'AV-INS-' . now()->format('ymd') . '-' . strtoupper(substr(uniqid(), -4)),
                'notes' => $note, 'date_avoir' => now()->toDateString(),
            ]);
            AvoirService::recomputeChain((int) $ins->client_id);
        }
    }

    // ── Places ───────────────────────────────────────────────────────────────

    private static function aLaPlace(VoyageDepart $d, int $places, ?int $sauf = null): bool
    {
        return $d->places === null || $d->placesPrises($sauf) + $places <= $d->places;
    }

    private static function complet(VoyageDepart $d, int $demande, ?int $sauf = null): never
    {
        $reste = max(0, $d->places - $d->placesPrises($sauf));
        self::refus($reste === 0 ? 'Ce départ est complet.' : "Il ne reste que {$reste} place" . ($reste > 1 ? 's' : '') . " sur ce départ, pour {$demande} demandée" . ($demande > 1 ? 's' : '') . '.', [
            'code' => 'complet', 'restantes' => $reste,
        ]);
    }

    private static function verifierOuvert(VoyageDepart $d, bool $dateLimite = true): void
    {
        match (true) {
            $d->statut === VoyageDepart::ANNULE => self::refus('Ce départ est annulé.'),
            $d->statut === VoyageDepart::FERME && $dateLimite => self::refus('Les inscriptions à ce départ sont fermées.'),
            $d->estPasse() => self::refus('Ce départ est déjà passé.'),
            $dateLimite && $d->date_limite && $d->date_limite->lt(now()->startOfDay())
                => self::refus('La date limite d\'inscription est passée (' . $d->date_limite->format('d/m/Y') . '). Modifiez-la dans le départ pour inscrire quand même.'),
            default => null,
        };
    }

    /** Une place se libère : l'agence est prévenue s'il y a une liste d'attente. */
    private static function prevenirListeAttente(Inscription $i, ?int $departId = null): void
    {
        $d = VoyageDepart::with('voyage')->find($departId ?? $i->depart_id);
        if (! $d || $d->statut === VoyageDepart::ANNULE || $d->estPasse() || $d->places === null) {
            return;
        }
        $libres = $d->places - (int) $d->inscriptions()->where('statut', Inscription::INSCRIT)->sum('nb_places');
        $n = $d->inscriptions()->where('statut', Inscription::ATTENTE)->where('nb_places', '<=', max(0, $libres))->count();
        if ($libres > 0 && $n > 0) {
            NotificationService::notifyAll(
                type:  'place_liberee',
                title: ($libres > 1 ? "{$libres} places se sont libérées" : 'Une place s\'est libérée') . " : {$d->voyage?->nom}",
                body:  NotificationService::phrases(
                    'Départ du ' . $d->date_depart->format('d/m/Y'),
                    NotificationService::pluriel($n, 'client') . ($n > 1 ? ' attendent' : ' attend') . " sur la liste d'attente : proposez-" . ($n > 1 ? 'leur' : 'lui') . ' la place',
                ),
                url:   "/departs/{$d->id}",
                data:  ['depart_id' => $d->id],
            );
        }
    }

    // ── Lignes et prix ───────────────────────────────────────────────────────

    private static function nouvellesLignes(VoyageDepart $depart, array $demandes): array
    {
        $tarifs = VoyageTarif::where('voyage_id', $depart->voyage_id)->where('actif', true)->get()->keyBy('id');
        $parTarif = [];
        foreach ($demandes as $l) {
            $q = (int) ($l['quantite'] ?? 0);
            if ($q > 0) {
                $parTarif[(int) $l['tarif_id']] = ($parTarif[(int) $l['tarif_id']] ?? 0) + $q;
            }
        }
        if (! $parTarif) {
            self::refus('Ajoutez au moins une personne.');
        }
        $out = [];
        foreach ($parTarif as $id => $q) {
            $t = $tarifs->get($id) ?? self::refus("Un des tarifs choisis n'existe plus pour ce voyage.");
            $out[] = ['tarif_id' => $t->id, 'libelle' => $t->libelle, 'prix_unitaire' => $depart->prixDe($t), 'personnes' => $t->personnes, 'quantite' => $q];
        }

        return $out;
    }

    /** Lignes existantes (id) : prix gardé ; nouveaux tarifs (tarif_id) : prix du jour. */
    private static function lignesModifiees(Inscription $ins, VoyageDepart $depart, array $demandes): array
    {
        $existantes = $ins->lignes()->get()->keyBy('id');
        $gardees = [];
        $nouvelles = [];
        foreach ($demandes as $l) {
            $q = (int) ($l['quantite'] ?? 0);
            if ($q <= 0) {
                continue;
            }
            $e = isset($l['id']) ? $existantes->get((int) $l['id'])
                : (isset($l['tarif_id']) ? $existantes->firstWhere('tarif_id', (int) $l['tarif_id']) : null);
            if ($e) {
                $base = $gardees[$e->id]['quantite'] ?? 0;
                $gardees[$e->id] = ['quantite' => $base + $q] + $e->only(['tarif_id', 'libelle', 'prix_unitaire', 'personnes']);
            } elseif (! empty($l['tarif_id'])) {
                $nouvelles[] = $l;
            } else {
                self::refus("Une des lignes n'existe plus : rechargez la page.");
            }
        }
        $out = array_values($gardees);
        if ($nouvelles) {
            $out = array_merge($out, self::nouvellesLignes($depart, $nouvelles));
        }
        if (! $out) {
            self::refus("Gardez au moins une personne, ou annulez l'inscription.");
        }

        return $out;
    }

    private static function places(array $lignes): int
    {
        return (int) array_sum(array_map(fn ($l) => $l['personnes'] * $l['quantite'], $lignes));
    }

    /** @return array{0: float, 1: float} total et remise */
    private static function total(array $lignes, float $remise): array
    {
        $brut = round(array_sum(array_map(fn ($l) => $l['prix_unitaire'] * $l['quantite'], $lignes)), 2);
        $remise = round(max(0, $remise), 2);
        if ($remise > $brut + self::EPS) {
            self::refus('La remise ne peut pas dépasser le prix (' . self::money($brut) . ').');
        }

        return [round($brut - $remise, 2), $remise];
    }

    private static function syncVoyageurs(Inscription $ins, array $voyageurs): void
    {
        $max = $ins->lignes()->get()->sum(fn ($l) => $l->quantite * max(1, $l->personnes));
        $voyageurs = array_values(array_filter($voyageurs, fn ($v) => trim((string) ($v['nom'] ?? '')) !== ''));
        if (count($voyageurs) > $max) {
            self::refus("Il y a plus de noms que de personnes inscrites ({$max}).");
        }
        $existants = $ins->voyageurs()->get()->keyBy('id');
        $gardes = [];
        foreach ($voyageurs as $i => $v) {
            $id = (int) ($v['id'] ?? 0);
            $champs = array_intersect_key($v, array_flip(['nom', 'prenom', 'telephone', 'date_naissance', 'nationalite', 'passeport_numero', 'passeport_expiration', 'remarques'])) + ['position' => $i];
            if ($id && $existants->has($id)) {
                $existants[$id]->update($champs);
                $gardes[] = $id;
            } else {
                $gardes[] = $ins->voyageurs()->create($champs)->id;
            }
        }
        $existants->except($gardes)->each->delete();
        foreach ($voyageurs as $v) {
            ClientIdentite::completer($ins->client, $v);
        }
    }

    // ── Outils ───────────────────────────────────────────────────────────────

    private static function verrouAgence(int $id): void
    {
        Agency::whereKey($id)->lockForUpdate()->first(['id']);
    }

    private static function verrouDepart(int $id): VoyageDepart
    {
        return VoyageDepart::whereKey($id)->lockForUpdate()->first() ?? self::refus("Ce départ n'existe plus.");
    }

    private static function verrouInscription(int $id): Inscription
    {
        return Inscription::whereKey($id)->lockForUpdate()->first() ?? self::refus("Cette inscription n'existe plus.");
    }

    private static function limitePlace(int $agencyId): ?\Illuminate\Support\Carbon
    {
        $h = VoyageReglages::pour(Agency::find($agencyId))['delai_heures'];

        return $h > 0 ? now()->addHours($h) : null;
    }

    /** « {PRÉFIXE}-INS-{AAMMJJ}-{NNN} », sous verrou de l'agence. */
    private static function reference(int $agencyId): string
    {
        $prefix = (Agency::find($agencyId)?->ref_prefix ?? 'UT') . '-INS-' . now()->format('ymd') . '-';
        $max = Inscription::where('reference', 'like', $prefix . '%')->lockForUpdate()->pluck('reference')
            ->map(fn ($r) => (int) substr((string) $r, strlen($prefix)))->max() ?? 0;

        return $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /** Recommence si deux écritures ont pris le même numéro ou se sont bloquées. */
    private static function transaction(callable $fn): mixed
    {
        for ($essai = 1; ; $essai++) {
            try {
                return DB::transaction($fn);
            } catch (QueryException $e) {
                $reessayer = in_array((int) ($e->errorInfo[1] ?? 0), [1062, 1205, 1213], true);
                if (! $reessayer || $essai >= 4 || DB::transactionLevel() > 0) {
                    throw $e;
                }
                usleep(50000 * $essai);
            }
        }
    }

    private static function money(float $v): string
    {
        return number_format($v, 0, ',', ' ') . ' XOF';
    }

    private static function refus(string $message, array $plus = []): never
    {
        throw new HttpResponseException(response()->json(['message' => $message] + $plus, 422));
    }
}
