<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\DemandeVisa;
use App\Models\DocumentSuivi;
use App\Models\Dossier;
use App\Models\EvisaDocument;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\LienSuivi;
use App\Models\Paiement;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Ce que le CLIENT voit de son dossier. Liste blanche : chaque champ est choisi
 * ici. Jamais de prix d'achat, de fees, de numéro de passeport, de notes
 * internes, ni d'autre dossier.
 *
 * Le lien ouvre une réservation, une demande de visa ou un dossier client entier.
 * Quand un achat fait partie d'une facture de dossier, l'argent se suit sur cette
 * facture : c'est elle que le client a reçue et qu'il règle.
 */
class SuiviClient
{
    public const PIECES_LIBELLES = [
        EvisaDocument::TYPE_PASSEPORT           => 'Passeport',
        EvisaDocument::TYPE_PHOTO_IDENTITE      => "Photo d'identité",
        EvisaDocument::TYPE_JUSTIFICATIF_VOYAGE => 'Justificatif de voyage',
        EvisaDocument::TYPE_FORMULAIRE          => 'Formulaire de demande',
    ];

    private const CATEGORIES = [
        'billet' => 'Billet', 'voucher' => 'Voucher', 'assurance' => "Attestation d'assurance",
        'visa' => 'Visa', 'programme' => 'Programme de voyage', 'autre' => 'Document',
    ];

    private const MODES = [
        'especes' => 'Espèces', 'wave' => 'Wave', 'orange_money' => 'Orange Money', 'free_money' => 'Mixx by Yas',
        'virement' => 'Virement', 'carte' => 'Carte bancaire', 'cheque' => 'Chèque', 'avoir' => 'Avoir',
    ];

    public static function pour(LienSuivi $lien): array
    {
        $d = $lien->dossier();
        if ($d instanceof Dossier) {
            return self::pourDossier($lien, $d);
        }
        $visa = $d instanceof DemandeVisa;
        $annule = self::estAnnule($d);
        $groupe = self::groupe($d);

        return [
            'agence'        => self::agence(Agency::find($lien->agency_id)),
            'type'          => $visa ? 'visa' : $d->type,
            'nature'        => $visa ? 'Visa' : (string) $d->type_label,
            'reference'     => $d->reference,
            'client'        => self::nom($d->client),
            'titre'         => $visa ? 'Visa ' . $d->pays_destination : self::titreReservation($d),
            'sous_titre'    => $visa ? self::sousTitreVisa($d) : self::sousTitreReservation($d),
            // Le jour du départ, pour le compte à rebours en tête de page
            'depart'        => $visa ? ($d->date_voyage ? Carbon::parse($d->date_voyage)->toDateString() : null) : self::debut($d),
            'annule'        => $annule,
            'etapes'        => $annule ? null : ($visa ? self::etapesVisa($d) : self::etapesReservation($d)),
            'details'       => $visa ? self::detailsVisa($d) : self::detailsReservation($d),
            'pieces'        => $visa ? self::pieces($d) : null,
            'elements'      => null,
            // L'achat se règle avec la facture de son dossier
            'facture_dossier' => $groupe ? ['numero' => $groupe->numero, 'reference' => Dossier::find($groupe->dossier_id)?->reference] : null,
            'reglement'     => self::reglement($d),
            'echeances'     => self::echeances($d),
            'paiements'     => self::paiements($d),
            'justificatifs' => self::justificatifs($d),
            'documents'     => self::documents($d),
            'peut_envoyer'  => ! $annule && self::depotOuvert($lien->agency_id),
            'expire_le'     => $lien->expireLe()->toDateString(),
        ];
    }

    /** Le dossier entier : chaque achat avec ses étapes, puis l'argent et les documents de tout le dossier. */
    private static function pourDossier(LienSuivi $lien, Dossier $d): array
    {
        $d->loadMissing('client');
        $elements = collect()
            ->concat($d->reservations()->with(['flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails', 'participants', 'passenger', 'forfait', 'produit'])
                ->get()->map(fn (Reservation $r) => self::elementReservation($r)))
            ->concat($d->visas()->with('demandeurs')->get()->map(fn (DemandeVisa $v) => self::elementVisa($v)))
            ->concat($d->inscriptions()->with(['depart.voyage', 'voyageurs'])->get()->map(fn (Inscription $i) => self::elementInscription($i)))
            ->sortBy(fn ($e) => ($e['annule'] ? '1' : '0') . ($e['date'] ?? '9999-12-31') . $e['reference'])
            ->values();
        $annule = self::estAnnule($d);
        $actifs = $elements->where('annule', false);
        $n = $actifs->count();
        $premier = $actifs->pluck('date')->filter()->min();

        return [
            'agence'          => self::agence(Agency::find($lien->agency_id)),
            'type'            => 'dossier',
            'nature'          => 'Dossier',
            'reference'       => $d->reference,
            'client'          => self::nom($d->client),
            'titre'           => $d->titre ?: 'Votre voyage',
            'sous_titre'      => implode(', ', array_filter([
                $n ? $n . ' prestation' . ($n > 1 ? 's' : '') : null,
                $premier ? 'premier départ le ' . self::date($premier) : null,
            ])) ?: null,
            'depart'          => $premier,
            'annule'          => $annule,
            'etapes'          => null,
            'details'         => [],
            'pieces'          => null,
            'elements'        => $elements->all(),
            'facture_dossier' => null,
            'reglement'       => self::reglement($d),
            'echeances'       => self::echeances($d),
            'paiements'       => self::paiements($d),
            'justificatifs'   => self::justificatifs($d),
            'documents'       => self::documents($d),
            'peut_envoyer'    => ! $annule && self::depotOuvert($lien->agency_id),
            'expire_le'       => $lien->expireLe()->toDateString(),
        ];
    }

    private static function elementReservation(Reservation $r): array
    {
        $annule = self::estAnnule($r);
        $debut = self::debut($r);

        return [
            'type' => 'reservation', 'id' => $r->id, 'reference' => (string) $r->reference, 'nature' => (string) $r->type_label,
            'titre' => self::titreReservation($r), 'sous_titre' => self::sousTitreReservation($r), 'annule' => $annule,
            'etapes' => $annule ? null : self::etapesReservation($r), 'details' => self::detailsReservation($r), 'pieces' => null,
            'date' => $debut,
        ];
    }

    /** Premier jour de la prestation (vol, arrivée à l'hôtel, prise du véhicule, début de l'assurance). */
    private static function debut(Reservation $r): ?string
    {
        $d = $r->flightDetails?->date_depart ?? $r->hotelDetails?->date_arrivee ?? $r->carDetails?->date_prise
            ?? $r->assuranceDetails?->date_debut ?? $r->date_depart;

        return $d ? Carbon::parse($d)->toDateString() : null;
    }

    private static function elementVisa(DemandeVisa $v): array
    {
        $annule = self::estAnnule($v);

        return [
            'type' => 'visa', 'id' => $v->id, 'reference' => (string) $v->reference, 'nature' => 'Visa',
            'titre' => 'Visa ' . $v->pays_destination, 'sous_titre' => self::sousTitreVisa($v), 'annule' => $annule,
            'etapes' => $annule ? null : self::etapesVisa($v), 'details' => self::detailsVisa($v), 'pieces' => $annule ? null : self::pieces($v),
            'date' => $v->date_voyage ? Carbon::parse($v->date_voyage)->toDateString() : null,
        ];
    }

    private static function elementInscription(Inscription $i): array
    {
        $annule = $i->statut === Inscription::ANNULEE;
        $dep = $i->depart;
        $fin = $dep?->date_retour ?? $dep?->date_depart;
        $places = (int) $i->nb_places;
        $voyageurs = $i->voyageurs->map(fn ($p) => self::nom($p))->filter()->unique();

        return [
            'type' => 'inscription', 'id' => $i->id, 'reference' => (string) $i->reference, 'nature' => 'Voyage',
            'titre' => (string) ($dep?->voyage?->nom ?? 'Voyage'),
            'sous_titre' => $dep?->date_depart ? ucfirst(Carbon::parse($dep->date_depart)->locale('fr')->isoFormat('dddd D MMMM YYYY')) : null,
            'annule' => $annule,
            'etapes' => $annule ? null : self::etapes(['Inscription enregistrée', 'Place réservée', 'Voyage effectué'], match (true) {
                $i->statut !== Inscription::INSCRIT                        => 1,
                $fin !== null && Carbon::parse($fin)->endOfDay()->isPast() => 3,
                default                                                    => 2,
            }),
            'details' => self::lignes([
                ['Destination', $dep?->voyage?->destination],
                ['Départ', self::date($dep?->date_depart)], ['Retour', self::date($dep?->date_retour)],
                ['Rendez-vous', $dep?->rendez_vous],
                ['Places', $places > 0 ? $places : null],
                [$voyageurs->count() > 1 ? 'Voyageurs' : 'Voyageur', $voyageurs->isNotEmpty() ? $voyageurs->implode(', ') : null],
            ]),
            'pieces' => null,
            'date' => $dep?->date_depart ? Carbon::parse($dep->date_depart)->toDateString() : null,
        ];
    }

    /** Coordonnées publiques de l'agence (affichées aussi quand le lien a expiré). */
    public static function agence(?Agency $a): ?array
    {
        if (! $a) {
            return null;
        }
        $couleur = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $a->primary_color) ? $a->primary_color : '#052468';

        return [
            'nom'       => $a->name,
            'logo_url'  => $a->logo_url,
            'couleur'   => $couleur,
            'telephone' => $a->phone,
            'email'     => $a->email_contact,
            'adresse'   => $a->address,
            'whatsapp'  => preg_match('/\d{6,}/', preg_replace('/\D/', '', (string) $a->paiement_whatsapp)) ? $a->paiement_whatsapp : $a->phone,
            'moyens'    => array_values(array_filter([
                $a->paiement_mobile ? ['label' => 'Wave / Orange Money', 'valeur' => $a->paiement_mobile] : null,
                $a->paiement_virement ? ['label' => 'Virement bancaire', 'valeur' => $a->paiement_virement] : null,
            ])),
        ];
    }

    /** L'agence peut-elle traiter un envoi ? (abonnement échu = lecture seule). */
    public static function depotOuvert(int $agencyId): bool
    {
        $a = Agency::find($agencyId);

        return $a && $a->canAccessApp() && ! $a->isTrialExpired() && ! $a->isPaidAccessExpired();
    }

    /** Un dossier est annulé quand tous ses achats le sont (un dossier vide ne l'est pas). */
    public static function estAnnule(Reservation|DemandeVisa|Dossier $d): bool
    {
        if ($d instanceof Dossier) {
            $tous = $d->reservations()->count() + $d->visas()->count() + $d->inscriptions()->count();
            $actifs = $d->reservations()->where('statut', '!=', Reservation::STATUT_ANNULE)->count()
                + $d->visas()->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->count()
                + $d->inscriptions()->where('statut', '!=', Inscription::ANNULEE)->count();

            return $tous > 0 && $actifs === 0;
        }

        return $d->statut === ($d instanceof DemandeVisa ? DemandeVisa::STATUT_ANNULE : Reservation::STATUT_ANNULE);
    }

    /**
     * Facture de dossier qui porte l'argent : celle du dossier lui-même, ou celle
     * qui regroupe la facture de l'achat.
     */
    public static function groupe(Reservation|DemandeVisa|Dossier $d): ?Facture
    {
        if ($d instanceof Dossier) {
            return FactureDossier::groupeActifDuDossier($d->id);
        }
        $g = $d->dossier_id ? FactureDossier::groupeActifDuDossier((int) $d->dossier_id) : null;

        return $g && Facture::where(LienSuivi::cle($d))->where('groupe_id', $g->id)->exists() ? $g : null;
    }

    /**
     * Un dossier suit la même règle que l'écran de l'agence (facturé moins reçu, plus
     * les achats confirmés pas encore facturés). Un achat regroupé suit la facture du
     * dossier ; un achat seul, son montant.
     *
     * @return array{total: float, paye: float, reste: float}
     */
    public static function reglement(Reservation|DemandeVisa|Dossier $d): array
    {
        if ($d instanceof Dossier) {
            Dossiers::charger($d);
            $t = Dossiers::totaux(Dossiers::elements($d));
            $sans = (float) $t['sans_facture']['montant'];

            return ['total' => round($t['facture'] + $sans, 2), 'paye' => round((float) $t['paye'], 2),
                'reste' => self::estAnnule($d) ? 0.0 : round($t['reste'] + $sans, 2)];
        }
        if ($g = self::groupe($d)) {
            $total = round((float) $g->montant_total, 2);
            $paye = FactureDossier::paye($g);

            return ['total' => $total, 'paye' => $paye, 'reste' => round(max(0, $total - $paye), 2)];
        }
        $total = round((float) $d->montant_total, 2);
        $paye = round((float) Paiement::where('statut', 'recu')
            ->whereIn('facture_id', Facture::where(LienSuivi::cle($d))->select('id'))->sum('montant'), 2);

        return ['total' => $total, 'paye' => $paye, 'reste' => self::estAnnule($d) ? 0.0 : round(max(0, $total - $paye), 2)];
    }

    /** Toutes les factures de l'achat ou du dossier, lignes d'une facture de dossier comprises. */
    private static function facturesBrutes(Reservation|DemandeVisa|Dossier $d): Builder
    {
        if (! $d instanceof Dossier) {
            return Facture::where(LienSuivi::cle($d));
        }

        return Facture::where(fn ($q) => $q->where('dossier_id', $d->id)
            ->orWhereIn('reservation_id', $d->reservations()->select('id'))
            ->orWhereIn('demande_visa_id', $d->visas()->select('id'))
            ->orWhereIn('inscription_id', $d->inscriptions()->select('id')));
    }

    /**
     * Factures remises au client (ni brouillon, ni annulée). Une facture regroupée
     * cède la place à la facture de son dossier : c'est elle que le client a reçue.
     */
    public static function factures(Reservation|DemandeVisa|Dossier $d): Builder
    {
        $brutes = self::facturesBrutes($d);

        return Facture::whereNotIn('statut', ['brouillon', 'annule', 'annulee'])
            ->where(fn ($q) => $q->whereIn('id', (clone $brutes)->whereNull('groupe_id')->select('id'))
                ->orWhereIn('id', (clone $brutes)->whereNotNull('groupe_id')->select('groupe_id')));
    }

    /** Factures dont les paiements se montrent au client. */
    private static function idsArgent(Reservation|DemandeVisa|Dossier $d): array
    {
        $ids = self::facturesBrutes($d)->pluck('id')->all();
        if ($g = self::groupe($d)) {
            $ids = array_merge($ids, FactureDossier::ids($g));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Paiement reçu vu du client : un paiement réparti sur la facture d'un dossier
     * se montre en un seul versement, avec la facture qu'il règle.
     *
     * @return array{0: Paiement, 1: Facture, 2: array} et le détail par mode s'il y en a plusieurs
     */
    public static function paiementPourRecu(Reservation|DemandeVisa|Dossier $d, int $id): array
    {
        $p = Paiement::where('statut', 'recu')->whereIn('facture_id', self::idsArgent($d))->findOrFail($id);
        $f = $p->facture;
        $g = $f?->groupe_id ? Facture::find($f->groupe_id) : null;

        [$vue, $modes] = EncaissementService::versement($p);

        return [$vue, $g && $g->statut !== 'annule' ? $g : $f, $modes];
    }

    /** Échéances à venir et passées des factures remises au client, dans l'ordre des dates. */
    public static function echeances(Reservation|DemandeVisa|Dossier $d): array
    {
        return self::factures($d)->with('echeances')->orderBy('id')->get()
            ->filter(fn (Facture $f) => $f->echeances->isNotEmpty())
            ->flatMap(fn (Facture $f) => array_map(fn ($e) => [
                'date' => $e['date'], 'libelle' => $e['libelle'], 'montant' => $e['montant'], 'reste' => $e['reste'],
                'etat' => $e['etat'], 'facture' => $f->numero,
            ], Echeancier::etats($f)))
            ->sortBy('date')->values()->all();
    }

    private static function justificatifs(Reservation|DemandeVisa|Dossier $d): array
    {
        return DocumentSuivi::where(LienSuivi::cle($d))->where('origine', DocumentSuivi::ORIGINE_CLIENT)
            ->latest('id')->limit(10)->get()
            ->map(fn ($j) => [
                'id' => $j->id, 'nom' => $j->original_name, 'montant' => $j->montant, 'statut' => $j->statut,
                'motif' => $j->statut === DocumentSuivi::REFUSE ? $j->motif : null, 'date' => $j->created_at?->toIso8601String(),
            ])->all();
    }

    /** Documents remis par l'agence ; pour un dossier, ceux de chacun de ses achats aussi. */
    public static function documentsAgence(Reservation|DemandeVisa|Dossier $d): Builder
    {
        $q = DocumentSuivi::where('origine', DocumentSuivi::ORIGINE_AGENCE)->where('visible_client', true);

        return $d instanceof Dossier
            ? $q->where(fn ($w) => $w->where('dossier_id', $d->id)
                ->orWhereIn('reservation_id', $d->reservations()->select('id'))
                ->orWhereIn('demande_visa_id', $d->visas()->select('id')))
            : $q->where(LienSuivi::cle($d));
    }

    /** État de chaque pièce attendue, par demandeur. */
    public static function pieces(DemandeVisa $d): array
    {
        $demandeurs = $d->demandeurs;
        $seul = $demandeurs->count() === 1;
        $docs = $d->documents()->get();

        $liste = $demandeurs->map(function ($p) use ($docs, $seul) {
            $siens = $docs->filter(fn ($x) => (int) $x->demandeur_id === (int) $p->id || ($seul && $x->demandeur_id === null));

            return [
                'id'     => $p->id,
                'nom'    => self::nom($p),
                'pieces' => array_map(fn ($type) => self::etatPiece($type, $siens->where('type', $type)), DemandeVisa::PIECES_REQUISES),
            ];
        })->values()->all();

        $toutes = collect($liste)->flatMap(fn ($p) => $p['pieces']);

        return [
            'demandeurs' => $liste,
            'total'      => $toutes->count(),
            'recues'     => $toutes->where('etat', 'recue')->count(),
            // Les pièces se collectent tant que le dossier n'est pas déposé
            'ouvert'     => $d->statut === DemandeVisa::STATUT_CONSTITUTION,
        ];
    }

    private static function etatPiece(string $type, $docs): array
    {
        $base = ['type' => $type, 'libelle' => self::PIECES_LIBELLES[$type] ?? $type, 'motif' => null];
        if ($docs->whereIn('statut', [EvisaDocument::STATUT_RECU, EvisaDocument::STATUT_VALIDE])->isNotEmpty()) {
            return $base + ['etat' => 'recue'];
        }
        $dernier = $docs->sortByDesc('id')->first();

        return match ($dernier?->statut) {
            EvisaDocument::STATUT_EN_ATTENTE => ['etat' => $dernier->depose_par_client ? 'verification' : 'manquante'] + $base,
            EvisaDocument::STATUT_REJETE     => ['etat' => 'refusee', 'motif' => $dernier->motif_rejet] + $base,
            default                          => ['etat' => 'manquante'] + $base,
        };
    }

    // ── Étapes ──────────────────────────────────────────────────────────────

    private static function etapes(array $libelles, int $courante): array
    {
        return ['courante' => $courante, 'total' => count($libelles), 'libelle' => $libelles[$courante - 1], 'libelles' => $libelles];
    }

    private static function etapesReservation(Reservation $r): array
    {
        $remis = [
            Reservation::TYPE_BILLET_AVION => 'Billet émis', Reservation::TYPE_HOTEL => 'Voucher remis',
            Reservation::TYPE_VOITURE => 'Voucher remis', Reservation::TYPE_ASSURANCE => 'Attestation remise',
        ][$r->type] ?? 'Documents remis';
        $fin = LienSuivi::finVoyage($r);

        $courante = match (true) {
            $r->statut !== Reservation::STATUT_CONFIRME      => 1,
            $fin !== null && $fin->copy()->endOfDay()->isPast() => 4,
            DocumentSuivi::where('reservation_id', $r->id)->where('origine', DocumentSuivi::ORIGINE_AGENCE)
                ->where('visible_client', true)->whereIn('categorie', ['billet', 'voucher', 'assurance', 'programme'])->exists() => 3,
            default => 2,
        };

        return self::etapes(['Demande enregistrée', 'Réservation confirmée', $remis,
            $r->type === Reservation::TYPE_ASSURANCE ? 'Couverture terminée' : 'Voyage effectué'], $courante);
    }

    private static function etapesVisa(DemandeVisa $d): array
    {
        // La décision elle-même (accord ou refus) n'est pas affichée : l'agence l'annonce.
        $ordre = [DemandeVisa::STATUT_CONSTITUTION, DemandeVisa::STATUT_DEPOSE, DemandeVisa::STATUT_EN_TRAITEMENT, DemandeVisa::STATUT_DECIDE, DemandeVisa::STATUT_RESTITUE];

        return self::etapes(
            ['Constitution du dossier', 'Dossier déposé', "Dossier en cours d'instruction", "Décision rendue, contactez l'agence", 'Passeport restitué'],
            max(1, (int) array_search($d->statut, $ordre, true) + 1)
        );
    }

    // ── Textes et détails ───────────────────────────────────────────────────

    private static function titreReservation(Reservation $r): string
    {
        $f = $r->flightDetails;

        return match (true) {
            $f && ($f->ville_depart || $f->ville_arrivee) => implode(' – ', array_filter([$f->ville_depart, $f->ville_arrivee])),
            (bool) $r->hotelDetails?->etablissement       => $r->hotelDetails->etablissement,
            (bool) $r->carDetails?->vehicule              => $r->carDetails->vehicule,
            (bool) $r->assuranceDetails?->libelle         => $r->assuranceDetails->libelle,
            default => $r->forfait?->nom ?: ($r->produit?->nom ?: $r->type_label),
        };
    }

    private static function sousTitreReservation(Reservation $r): ?string
    {
        $debut = $r->flightDetails?->date_depart ?? $r->hotelDetails?->date_arrivee ?? $r->carDetails?->date_prise
            ?? $r->assuranceDetails?->date_debut ?? $r->date_depart;

        return $debut ? ucfirst(Carbon::parse($debut)->locale('fr')->isoFormat('dddd D MMMM YYYY')) : null;
    }

    private static function sousTitreVisa(DemandeVisa $d): string
    {
        $n = $d->demandeurs->count();

        return implode(', ', array_filter([
            $d->type_visa ? ucfirst(str_replace('_', ' ', $d->type_visa)) : null,
            $n . ' demandeur' . ($n > 1 ? 's' : ''),
            $d->date_voyage ? 'voyage le ' . Carbon::parse($d->date_voyage)->locale('fr')->isoFormat('D MMMM YYYY') : null,
        ]));
    }

    private static function detailsReservation(Reservation $r): array
    {
        $lignes = [];
        if ($f = $r->flightDetails) {
            $lignes = [
                ['Compagnie', implode(', ', array_filter([$f->compagnie, $f->classe]))],
                ['Référence de réservation', $f->pnr],
                ['Départ', self::date($f->date_depart)], ['Arrivée', self::date($f->date_arrivee)],
            ];
        } elseif ($h = $r->hotelDetails) {
            $lignes = [
                ['Établissement', $h->etablissement], ['Ville', $h->ville],
                ['Arrivée', self::date($h->date_arrivee)], ['Départ', self::date($h->date_depart)],
                ['Nuits', $h->nb_nuits ?: null], ['Chambres', implode(' × ', array_filter([$h->nb_chambres, $h->type_chambre]))],
                ['Pension', $h->pension], ['Numéro de confirmation', $h->numero_confirmation],
            ];
        } elseif ($c = $r->carDetails) {
            $lignes = [
                ['Véhicule', implode(' × ', array_filter([(int) $c->nb_vehicules > 1 ? $c->nb_vehicules : null, $c->vehicule]))],
                ['Prise en charge', implode(', ', array_filter([self::date($c->date_prise), $c->lieu_prise]))],
                ['Restitution', implode(', ', array_filter([self::date($c->date_restitution), $c->lieu_restitution]))],
                ['Chauffeur', $c->avec_chauffeur ? 'Avec chauffeur' : 'Sans chauffeur'], ['Numéro de confirmation', $c->numero_confirmation],
            ];
        } elseif ($a = $r->assuranceDetails) {
            $lignes = [['Contrat', $a->libelle], ['Début', self::date($a->date_debut)], ['Fin', self::date($a->date_fin)]];
        } else {
            $lignes = [['Prestation', $r->forfait?->nom ?: $r->produit?->nom], ['Type', $r->type_label]];
        }

        $personnes = $r->participants->map(fn ($p) => self::nom($p))->filter();
        if ($personnes->isEmpty() && $r->passenger) {
            $personnes = collect([self::nom($r->passenger)]);
        }
        if ($personnes->isNotEmpty()) {
            $lignes[] = [$personnes->count() > 1 ? 'Voyageurs' : 'Voyageur', $personnes->unique()->implode(', ')];
        } elseif ((int) $r->nombre_personnes > 1) {
            $lignes[] = ['Personnes', $r->nombre_personnes];
        }

        return self::lignes($lignes);
    }

    private static function detailsVisa(DemandeVisa $d): array
    {
        return self::lignes([
            ['Destination', $d->pays_destination],
            ['Départ', self::date($d->date_voyage)], ['Retour', self::date($d->date_retour)],
            ['Durée du séjour', $d->duree_sejour],
            ['Dossier déposé le', self::date($d->date_depot)], ['Passeport restitué le', self::date($d->date_restitution)],
        ]);
    }

    /** Un versement réparti sur plusieurs achats, ou réglé en plusieurs modes, reste une seule ligne, à son montant total. */
    private static function paiements(Reservation|DemandeVisa|Dossier $d): array
    {
        return Paiement::where('statut', 'recu')->whereIn('facture_id', self::idsArgent($d))
            ->orderBy('id')->get()
            ->groupBy(fn (Paiement $p) => $p->versement ?: $p->lot ?: 'p' . $p->id)
            ->map(fn ($parts) => ['p' => $parts->first(), 'montant' => round((float) $parts->sum('montant'), 2),
                'modes' => $parts->pluck('mode_paiement')->unique()->map(fn ($m) => self::mode((string) $m))->implode(', ')])
            ->sortByDesc(fn ($x) => sprintf('%s-%012d', Carbon::parse($x['p']->date_paiement ?? $x['p']->created_at)->toDateString(), $x['p']->id))
            ->take(20)
            ->map(fn ($x) => ['id' => $x['p']->id, 'montant' => $x['montant'], 'date' => self::date($x['p']->date_paiement),
                'mode' => $x['modes']])
            ->values()->all();
    }

    private static function documents(Reservation|DemandeVisa|Dossier $d): array
    {
        $agence = self::documentsAgence($d)->orderBy('id')->get()
            ->map(fn ($x) => ['kind' => 'document', 'id' => $x->id, 'libelle' => $x->label ?: (self::CATEGORIES[$x->categorie] ?? 'Document')]);
        $factures = self::factures($d)->orderBy('id')->get()
            ->map(fn ($f) => ['kind' => 'facture', 'id' => $f->id, 'libelle' => ($f->estGroupe() ? 'Facture du dossier ' : 'Facture ') . $f->numero]);

        return $agence->concat($factures)->values()->all();
    }

    private static function lignes(array $paires): array
    {
        return array_values(array_map(
            fn ($p) => ['label' => $p[0], 'valeur' => (string) $p[1]],
            array_filter($paires, fn ($p) => filled($p[1]))
        ));
    }

    public static function mode(string $m): string
    {
        return self::MODES[$m] ?? $m;
    }

    public static function nom($p): string
    {
        return $p ? trim(($p->prenom ?? '') . ' ' . ($p->nom ?? '')) : '';
    }

    private static function date($d): ?string
    {
        return $d ? Carbon::parse($d)->locale('fr')->isoFormat('D MMMM YYYY') : null;
    }
}
