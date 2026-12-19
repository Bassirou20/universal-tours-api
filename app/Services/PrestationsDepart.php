<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Cotation;
use App\Models\CotationLigne;
use App\Models\Depense;
use App\Models\DepartPrestation as P;
use App\Models\Fournisseur;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\VoyageDepart;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Production d'un départ : les prestations à réserver, pour tout le groupe ou pour une inscription.
 *
 *  - Une option porte sa date limite ; réservée, elle n'en a plus.
 *  - Le prix d'achat n'est enregistré qu'une fois, dans la dépense « à payer » du départ, tenue
 *    à jour ici tant qu'elle n'est pas payée (payée, elle se corrige dans Dépenses).
 *  - Les lignes d'une cotation acceptée, les coûts déjà saisis ou le départ précédent du même
 *    voyage donnent les prestations sans rien retaper.
 */
class PrestationsDepart
{
    public const SOURCE = 'prestation';

    /** Type de vente dont le fournisseur est le plus proche : un nouveau fournisseur d'hébergement est un hôtel. */
    private const VENTES = ['Hébergement' => Reservation::TYPE_HOTEL, 'Assurance' => Reservation::TYPE_ASSURANCE, 'Visa' => Reservation::TYPE_EVISA];
    private const DEPENSES = ['Transport' => 'transport', 'Transfert' => 'transport', 'Hébergement' => 'hotel_externe'];
    private const DE_DEPENSE = ['transport' => 'Transport', 'hotel_externe' => 'Hébergement', 'billet_externe' => 'Transport'];

    public static function creer(VoyageDepart $depart, array $data): P
    {
        self::refuserDepartAnnule($depart);

        return DB::transaction(function () use ($depart, $data) {
            $p = new P(['depart_id' => $depart->id, 'agency_id' => $depart->agency_id, 'statut' => P::A_RESERVER]);
            self::remplir($p, $depart, $data);
            $p->save();
            self::depense($p, $data);

            return $p;
        });
    }

    public static function modifier(P $prestation, array $data): P
    {
        return DB::transaction(function () use ($prestation, $data) {
            $p = P::whereKey($prestation->id)->lockForUpdate()->firstOrFail();
            self::remplir($p, $p->depart, $data);
            $p->save();
            self::depense($p, $data);

            return $p;
        });
    }

    /** La dépense « à payer » part avec la prestation ; payée, elle reste dans les coûts. */
    public static function supprimer(P $p): void
    {
        DB::transaction(function () use ($p) {
            $depense = $p->depense;
            $p->delete();
            if ($depense && $depense->statut !== 'paye') {
                $depense->delete();
            }
        });
    }

    /** Même statut pour plusieurs prestations du départ (« Tout passer en réservée »). */
    public static function statuer(VoyageDepart $depart, array $ids, array $data): int
    {
        return DB::transaction(function () use ($depart, $ids, $data) {
            $liste = P::where('depart_id', $depart->id)->whereIn('id', $ids)->lockForUpdate()->get();
            foreach ($liste as $p) {
                self::remplir($p, $depart, $data);
                $p->save();
            }

            return $liste->count();
        });
    }

    /**
     * Reprendre sans rien retaper : les coûts déjà saisis sur ce départ, ou les prestations du
     * dernier départ du même voyage, décalées à la nouvelle date et à réserver de nouveau.
     */
    public static function reprendre(VoyageDepart $depart, string $source): int
    {
        self::refuserDepartAnnule($depart);

        return DB::transaction(function () use ($depart, $source) {
            VoyageDepart::whereKey($depart->id)->lockForUpdate()->first(); // deux clics ne doublent pas
            if ($source === 'couts') {
                $couts = self::coutsSansPrestation($depart);
                foreach ($couts as $d) {
                    P::create([
                        'agency_id' => $depart->agency_id, 'depart_id' => $depart->id, 'statut' => P::A_RESERVER,
                        'categorie' => self::DE_DEPENSE[$d->categorie] ?? 'Autre', 'libelle' => mb_substr((string) $d->libelle, 0, 190),
                        'depense_id' => $d->id,
                    ] + self::fournisseurConnu($d->fournisseur_nom));
                }

                return $couts->count();
            }

            $modele = self::departModele($depart);
            if (! $modele || P::where('depart_id', $depart->id)->exists()) {
                return 0;
            }
            $ecart = (int) $modele->date_depart->diffInDays($depart->date_depart, false);
            $module = self::avecDepenses((int) $depart->agency_id);
            $liste = P::where('depart_id', $modele->id)->whereNull('inscription_id')->with('depense')->orderBy('id')->get();
            foreach ($liste as $p) {
                $n = P::create([
                    'agency_id' => $depart->agency_id, 'depart_id' => $depart->id, 'statut' => P::A_RESERVER,
                    'date_debut' => $p->date_debut?->copy()->addDays($ecart), 'date_fin' => $p->date_fin?->copy()->addDays($ecart),
                ] + $p->only(['categorie', 'libelle', 'detail', 'heure', 'lieu', 'fournisseur_id', 'fournisseur_nom', 'remarques', 'bon_destinataire']));
                if ($module && $p->depense) {
                    self::depense($n, ['cout' => (float) $p->depense->montant]);
                }
            }

            return $liste->count();
        });
    }

    /** Le dernier départ du même voyage qui a des prestations, hors départs annulés. */
    public static function departModele(VoyageDepart $depart): ?VoyageDepart
    {
        return VoyageDepart::where('voyage_id', $depart->voyage_id)->whereKeyNot($depart->id)->where('statut', '!=', VoyageDepart::ANNULE)
            ->whereIn('id', P::whereNull('inscription_id')->select('depart_id'))
            ->orderByDesc('date_depart')->orderByDesc('id')->first();
    }

    /** Coûts du départ qui ne sont rattachés à aucune prestation. */
    public static function coutsSansPrestation(VoyageDepart $depart): Collection
    {
        return Depense::where('depart_id', $depart->id)
            ->whereNotIn('id', P::where('depart_id', $depart->id)->whereNotNull('depense_id')->select('depense_id'))
            ->orderBy('id')->get();
    }

    /**
     * Cotation acceptée : chaque coût de la formule choisie devient une prestation à réserver.
     *
     * @param array<int, int> $depenses id de la dépense créée, par position de ligne
     */
    public static function depuisCotation(Cotation $cotation, VoyageDepart $depart, array $depenses): int
    {
        $montants = $cotation->calcul()['montants'] ?? [];
        $n = 0;
        foreach ($cotation->lignes->values() as $i => $l) {
            if (($montants[$i] ?? null) === null) {
                continue; // ligne d'une autre formule
            }
            P::create([
                'agency_id' => $cotation->agency_id, 'depart_id' => $depart->id, 'statut' => P::A_RESERVER,
                'categorie' => in_array($l->categorie, P::CATEGORIES, true) ? $l->categorie : 'Autre',
                'libelle' => mb_substr((string) $l->prestation, 0, 190), 'detail' => self::detailLigne($l),
                'depense_id' => $depenses[$i] ?? null,
            ] + self::fournisseurConnu($l->fournisseur));
            $n++;
        }

        return $n;
    }

    /** Inscription reportée sur un autre départ : ce qui n'est réservé que pour elle la suit. */
    public static function suivreInscription(Inscription $i, int $departId): void
    {
        foreach (P::where('inscription_id', $i->id)->where('depart_id', '!=', $departId)->get() as $p) {
            $p->update(['depart_id' => $departId]);
            if ($p->depense_id) {
                Depense::whereKey($p->depense_id)->update(['depart_id' => $departId]);
            }
        }
    }

    /** Premier bon : il reçoit son numéro, gardé ensuite. Seulement pour une prestation réservée. */
    public static function emettreBon(P $prestation, ?string $destinataire): P
    {
        return DB::transaction(function () use ($prestation, $destinataire) {
            Agency::whereKey($prestation->agency_id)->lockForUpdate()->first(); // numéros à la suite
            $p = P::whereKey($prestation->id)->lockForUpdate()->firstOrFail();
            self::exigerReservee($p);
            $p->bon_destinataire = Fournisseur::nomPropre($destinataire) ?: null;
            if (! $p->bon_numero) {
                $prefix = (Agency::find($p->agency_id)?->ref_prefix ?? 'UT') . '-BON-' . now()->format('ymd') . '-';
                $max = P::where('bon_numero', 'like', $prefix . '%')->pluck('bon_numero')->map(fn ($n) => (int) substr((string) $n, strlen($prefix)))->max() ?? 0;
                $p->bon_numero = $prefix . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
                $p->bon_emis_le = now();
            }
            $p->save();

            return $p;
        });
    }

    public static function exigerReservee(P $p): void
    {
        if ($p->statut !== P::RESERVEE) {
            throw ValidationException::withMessages(['statut' => "Le bon d'échange se fait une fois la prestation réservée."]);
        }
    }

    /** Ce que voit l'agence ; le prix d'achat seulement avec le module Dépenses. */
    public static function presenter(P $p, bool $module): array
    {
        $ins = $p->inscription;

        return $p->only(['id', 'depart_id', 'inscription_id', 'categorie', 'libelle', 'detail', 'heure', 'lieu', 'fournisseur_id', 'fournisseur_nom',
            'statut', 'numero_confirmation', 'remarques', 'bon_numero', 'bon_destinataire']) + [
            'date_debut'      => $p->date_debut?->toDateString(),
            'date_fin'        => $p->date_fin?->toDateString(),
            'option_jusqu_au' => $p->option_jusqu_au?->toDateString(),
            'cout'            => $module && $p->depense ? round((float) $p->depense->montant, 2) : null,
            'cout_paye'       => $module && $p->depense?->statut === 'paye',
            'inscription'     => $ins ? ['id' => $ins->id, 'reference' => $ins->reference, 'statut' => $ins->statut,
                'client' => trim("{$ins->client?->prenom} {$ins->client?->nom}") ?: null] : null,
        ];
    }

    public static function avecDepenses(int $agencyId): bool
    {
        return Agency::find($agencyId)?->hasModule('suppliers_expenses') ?? false;
    }

    // ────────────────────────────────────────────────────────────────────────

    private static function remplir(P $p, VoyageDepart $depart, array $data): void
    {
        if (array_key_exists('inscription_id', $data) && $data['inscription_id']
            && ! Inscription::whereKey($data['inscription_id'])->where('depart_id', $depart->id)->exists()) {
            throw ValidationException::withMessages(['inscription_id' => "Cette inscription n'est pas sur ce départ."]);
        }
        $p->fill(array_diff_key($data, array_flip(['cout', 'fournisseur_id', 'fournisseur_nom', 'agency_id', 'depart_id', 'depense_id', 'bon_numero', 'bon_emis_le'])));
        if (array_key_exists('fournisseur_id', $data) || array_key_exists('fournisseur_nom', $data)) {
            $p->fill(Fournisseur::pourVente($data, self::VENTES[$p->categorie] ?? null));
        }
        if ($p->statut !== P::OPTION) {
            $p->option_jusqu_au = null;
        }
        if ($p->date_debut && $p->date_fin && $p->date_fin->lt($p->date_debut)) {
            throw ValidationException::withMessages(['date_fin' => 'La fin ne peut pas précéder le début.']);
        }
    }

    /** Crée, met à jour ou retire la dépense du départ. Sans « cout » dans les données, seuls le nom et le fournisseur suivent. */
    private static function depense(P $p, array $data): void
    {
        $depense = $p->depense_id ? Depense::find($p->depense_id) : null;
        $demande = array_key_exists('cout', $data) && self::avecDepenses((int) $p->agency_id);
        $cout = $demande ? round((float) ($data['cout'] ?? 0), 2) : ($depense ? round((float) $depense->montant, 2) : 0.0);

        if ($depense?->statut === 'paye') {
            if ($demande && abs($cout - (float) $depense->montant) > 0.5) {
                throw ValidationException::withMessages(['cout' => "Ce prix d'achat est déjà payé : il se corrige dans Dépenses."]);
            }

            return;
        }
        if (! $depense && $cout <= 0) {
            return;
        }
        if ($cout <= 0) {
            $p->update(['depense_id' => null]);
            $depense->delete();

            return;
        }
        $valeurs = ['libelle' => $p->libelle, 'fournisseur_nom' => $p->fournisseur_nom, 'categorie' => self::DEPENSES[$p->categorie] ?? 'autre', 'montant' => $cout];
        if ($depense) {
            $depense->update($depense->source === CotationDepenseService::SOURCE ? array_diff_key($valeurs, ['libelle' => 1]) : $valeurs);

            return;
        }
        $depense = new Depense($valeurs + [
            'agency_id' => $p->agency_id, 'depart_id' => $p->depart_id, 'date_depense' => now()->toDateString(), 'statut' => 'en_attente',
        ]);
        $depense->source = self::SOURCE;
        $depense->save();
        $p->update(['depense_id' => $depense->id]);
    }

    /** Fournisseur déjà enregistré à ce nom ; un nom inconnu est gardé tel quel, sans créer de fiche. */
    private static function fournisseurConnu(?string $nom): array
    {
        $nom = Fournisseur::nomPropre($nom);
        if ($nom === '') {
            return [];
        }
        $f = Fournisseur::parNom($nom);

        return ['fournisseur_id' => $f?->id, 'fournisseur_nom' => mb_substr($f?->nom ?? $nom, 0, 150)];
    }

    /** « 12 nuits, en chambre double » : la quantité de la cotation, sans aucun prix. */
    private static function detailLigne(CotationLigne $l): ?string
    {
        $q = (float) $l->quantite;
        $unite = $l->unite ? $l->unite . ($q > 1 && $l->unite !== 'repas' ? 's' : '') : null;
        $parts = [
            $unite && $q > 0 ? rtrim(rtrim(number_format($q, 2, ',', ' '), '0'), ',') . ' ' . $unite : null,
            $l->type === 'chambre' && $l->capacite ? ([1 => 'chambre individuelle', 2 => 'chambre double', 3 => 'chambre triple', 4 => 'chambre quadruple'][$l->capacite] ?? "chambre de {$l->capacite}") : null,
            $l->type === 'vehicule' && $l->capacite ? "véhicule de {$l->capacite} places" : null,
        ];

        return implode(', ', array_filter($parts)) ?: null;
    }

    private static function refuserDepartAnnule(VoyageDepart $d): void
    {
        if ($d->statut === VoyageDepart::ANNULE) {
            throw ValidationException::withMessages(['depart_id' => 'Ce départ est annulé : rien ne peut plus y être ajouté.']);
        }
    }
}
