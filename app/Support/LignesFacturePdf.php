<?php

namespace App\Support;

use App\Models\Facture;
use App\Models\Reservation;
use Illuminate\Support\Collection;

/**
 * Lignes du tableau de la facture PDF : la prestation en titre, son détail, puis les voyageurs.
 * Un prix par voyageur quand chacun a son tarif sur le billet, ou quand il est sûr (même prix
 * pour tous, aucun enfant) ; sinon le prix reste sur la ligne de la prestation. Jamais de prix d'achat, de frais ni de passeport.
 *
 * Chaque ligne : ref, texte, sous (détail en clair), gras, pu, qte, montant, tva (null = case vide).
 */
class LignesFacturePdf
{
    private const CLASSES = ['economique' => 'classe économique', 'économique' => 'classe économique', 'eco' => 'classe économique', 'éco' => 'classe économique',
        'business' => 'classe affaires', 'affaires' => 'classe affaires', 'premiere' => 'première classe', 'première' => 'première classe', 'first' => 'première classe'];

    /**
     * @param  float  $base  montant hors TVA de la facture (le total quand la TVA est coupée)
     * @param  float  $tva   TVA de la facture (0 quand elle est coupée)
     */
    public static function construire(Facture $f, ?Collection $lignesDossier, float $base, float $tva): array
    {
        $tvaCase = $tva > 0 ? $tva : null;

        // Facture d'un dossier : le dossier en titre, puis une ligne par achat
        if ($lignesDossier !== null) {
            $d = $f->dossier;
            $titre = self::ligne($d?->reference ?: $f->numero, 'Dossier' . ($d?->titre ? ' : ' . $d->titre : ''), null, true);

            return array_merge([$titre], $lignesDossier->flatMap(function ($l) use ($tva) {
                $horsTva = $l['montant'] - ($l['tva'] ?? 0);
                $passagers = $l['passagers'] ?? [];
                $case = $tva > 0 ? (float) ($l['tva'] ?? 0) : null;

                return $passagers ? [self::ligne($l['reference'], $l['libelle'], null, true, null, null, null, $case), ...self::parPassager($passagers)]
                    : [self::ligne($l['reference'], $l['libelle'], null, true, $horsTva, 1, $horsTva, $case)];
            })->all());
        }

        $penalite = ($f->nature ?? Facture::DOSSIER) === Facture::PENALITE;
        [$ref, $titre, $detail, $personnes] = self::prestation($f);
        if ($penalite) {
            $titre = "Pénalité d'annulation : " . $titre;
        }

        // Voyage : les tarifs convenus (adulte, enfant…), puis la remise
        $i = $f->inscription;
        if ($i && ! $penalite && $i->statut === 'inscrit' && $i->lignes->isNotEmpty()) {
            $lignes = [self::ligne($ref, $titre, $detail, true, null, null, null, $tvaCase)];
            foreach ($i->lignes as $l) {
                $lignes[] = self::ligne(null, '- ' . $l->libelle, null, true, (float) $l->prix_unitaire, (int) $l->quantite, (float) $l->prix_unitaire * $l->quantite);
            }
            if ($i->remise > 0) {
                $lignes[] = self::ligne(null, '- Remise', null, true, -(float) $i->remise, 1, -(float) $i->remise);
            }
            if ($personnes) {
                $lignes[] = self::ligne(null, 'Voyageurs : ' . implode(', ', array_column($personnes, 'nom')), null, false);
            }

            return $lignes;
        }

        // Billets à des tarifs différents : le prix de chaque passager à côté de son nom
        $tarifs = ! $penalite && $f->reservation ? TarifsPassagers::prix($f->reservation, $base) : null;
        if ($tarifs) {
            return [self::ligne($ref, $titre, $detail, true, null, null, null, $tvaCase), ...self::parPassager(self::passagers($f->reservation, $tarifs))];
        }

        $n = count($personnes);
        $enfant = collect($personnes)->contains('enfant', true);
        $parPersonne = $n >= 2 ? $base / $n : null;
        $egal = $parPersonne !== null && abs(round($parPersonne) * $n - $base) < 0.5;

        // Même prix pour chacun, sans enfant ni TVA : une ligne de prix par voyageur, comme sur la proforma
        if ($egal && ! $enfant && ! $penalite && $tva <= 0) {
            $lignes = [self::ligne($ref, $titre, $detail, true)];
            foreach ($personnes as $p) {
                $lignes[] = self::ligne(null, '- ' . $p['nom'], null, true, round($parPersonne), 1, round($parPersonne));
            }

            return $lignes;
        }

        // Sinon le prix sur la prestation (par demandeur pour un visa), les noms en dessous
        $visa = $f->demandeVisa && ! $penalite && $egal;
        $lignes = [self::ligne($ref, $titre, $detail, true, $visa ? round($parPersonne) : $base, $visa ? $n : 1, $base, $tvaCase)];
        if (! $penalite) {
            foreach ($personnes as $p) {
                $lignes[] = self::ligne(null, '- ' . $p['nom'] . ($p['enfant'] ? ' (enfant)' : ''), null, true);
            }
        }

        return $lignes;
    }

    /** [référence, titre, détail, voyageurs [['nom' => …, 'enfant' => bool]]] */
    private static function prestation(Facture $f): array
    {
        if ($r = $f->reservation) {
            [$titre, $detail, $pnr] = self::reservation($r);
            // Passagers sous des PNR différents : chacun le sien à côté de son nom
            $pnrs = $r->type === Reservation::TYPE_BILLET_AVION
                ? $r->participants->where('role', 'passenger')->pluck('pnr')->map(fn ($p) => mb_strtoupper(trim((string) $p)))->filter()->unique()
                : collect();
            if ($pnrs->count() === 1) {
                $pnr = $pnrs->first();
            }
            $chacun = $pnrs->count() > 1;
            if ($chacun) {
                $pnr = null;
            }
            $personnes = $r->participants->map(fn ($p) => ['nom' => self::nom($p->prenom, $p->nom) . ($chacun && trim((string) $p->pnr) !== '' ? ', PNR ' . mb_strtoupper(trim($p->pnr)) : ''),
                'enfant' => in_array(strtolower((string) $p->role), ['child', 'enfant'], true) || ($p->age !== null && (int) $p->age < 12)])->all();

            // La référence d'un billet est souvent son PNR : il n'est alors écrit qu'une fois
            $ref = $pnr && strcasecmp($pnr, (string) $r->reference) === 0 ? 'PNR ' . $pnr : trim($r->reference . ($pnr ? "\nPNR " . $pnr : ''));

            return [$ref, $titre, $detail, $personnes];
        }
        if ($v = $f->demandeVisa) {
            $type = trim(str_replace('_', ' ', (string) $v->type_visa));
            $personnes = $v->demandeurs->map(fn ($d) => ['nom' => self::nom($d->prenom, $d->nom),
                'enfant' => $d->date_naissance && $d->date_naissance->age < 12])->all();

            return [$v->reference, trim('Visa ' . $type) . ($v->pays_destination ? ' – ' . $v->pays_destination : ''), null, $personnes];
        }
        if ($i = $f->inscription) {
            $d = $i->depart;
            $detail = $d?->date_depart ? self::periode($d->date_depart, $d->date_retour ?? null) : null;
            $personnes = $i->voyageurs->map(fn ($p) => ['nom' => self::nom($p->prenom, $p->nom),
                'enfant' => $p->date_naissance && $p->date_naissance->age < 12])->all();

            return [$i->reference, $d?->voyage?->nom ?? 'Voyage', $detail, $personnes];
        }

        return [$f->numero, 'Prestation', null, []];
    }

    /** [titre, détail, PNR] d'une réservation, selon sa sorte. */
    private static function reservation(Reservation $r): array
    {
        $nomProduit = $r->forfait?->nom ?? $r->produit?->nom;
        $pnr = null;
        [$titre, $parts] = match ($r->type) {
            Reservation::TYPE_BILLET_AVION => (function () use ($r, &$pnr) {
                $v = $r->flightDetails;
                $pnr = $v?->pnr ?: null;
                $trajet = implode(' – ', array_filter([$v?->ville_depart, $v?->ville_arrivee]));

                return [trim("Billet d'avion " . $trajet), [
                    $v?->date_depart ? self::periode($v->date_depart, $v->date_arrivee) : null,
                    $v?->compagnie,
                    $v?->classe ? (self::CLASSES[mb_strtolower(trim($v->classe))] ?? 'classe ' . mb_strtolower($v->classe)) : null,
                ]];
            })(),
            Reservation::TYPE_HOTEL => (function () use ($r) {
                $h = $r->hotelDetails;
                $chambres = $h?->nb_chambres ? $h->nb_chambres . ' chambre' . ($h->nb_chambres > 1 ? 's' : '') . ($h->type_chambre ? ' ' . mb_strtolower($h->type_chambre) : '') : $h?->type_chambre;

                $nomHotel = implode(', ', array_filter([$h?->etablissement, $h?->ville]));

                return [preg_match('/^h[oô]tel\b/iu', $nomHotel) ? $nomHotel : trim('Hôtel ' . $nomHotel), [
                    $h?->date_arrivee ? self::periode($h->date_arrivee, $h->date_depart) : null,
                    $chambres, $h?->pension,
                    $h?->numero_confirmation ? 'confirmation n° ' . $h->numero_confirmation : null,
                ]];
            })(),
            Reservation::TYPE_VOITURE => (function () use ($r) {
                $c = $r->carDetails;
                $lieux = implode(' – ', array_unique(array_filter([$c?->lieu_prise, $c?->lieu_restitution])));

                return [trim('Location de voiture ' . ($c?->vehicule ?? '')), [
                    $c?->date_prise ? self::periode($c->date_prise, $c->date_restitution) : null,
                    $lieux ?: null,
                    $c?->nb_vehicules > 1 ? $c->nb_vehicules . ' véhicules' : null,
                    $c?->avec_chauffeur ? 'avec chauffeur' : null,
                ]];
            })(),
            Reservation::TYPE_ASSURANCE => (function () use ($r) {
                $a = $r->assuranceDetails;

                return [trim('Assurance ' . ($a?->libelle ?? '')), [$a?->date_debut ? self::periode($a->date_debut, $a->date_fin) : null]];
            })(),
            Reservation::TYPE_EVISA => (function () use ($r) {
                $e = $r->evisaDetails;

                return [trim('E-Visa / Assistance visa' . ($e?->pays_destination ? ' – ' . $e->pays_destination : '')), [
                    $e?->type_visa ? 'visa ' . str_replace('_', ' ', $e->type_visa) : null,
                    $e?->date_voyage ? 'voyage le ' . $e->date_voyage->format('d/m/Y') : null,
                ]];
            })(),
            default => [$r->type_label, []],
        };
        if ($nomProduit && ! str_contains($titre, $nomProduit)) {
            $parts[] = $nomProduit;
        }
        $detail = implode(', ', array_filter($parts));

        return [$titre, $detail !== '' ? $detail : null, $pnr];
    }

    private static function periode($debut, $fin): string
    {
        $d = \Carbon\Carbon::parse($debut)->format('d/m/Y');
        $f = $fin ? \Carbon\Carbon::parse($fin)->format('d/m/Y') : null;

        return $f && $f !== $d ? "du {$d} au {$f}" : "le {$d}";
    }

    /** Passagers d'un billet avec leur prix ; le PNR de chacun seulement quand ils diffèrent. */
    public static function passagers(Reservation $r, array $prix): array
    {
        $pnr = fn ($p) => mb_strtoupper(trim((string) $p->pnr));
        $gens = $r->participants->where('role', 'passenger')->sortBy('id');
        $chacun = $gens->map($pnr)->filter()->unique()->count() > 1;

        return $gens->map(fn ($p) => ['nom' => self::nom($p->prenom, $p->nom) . ($chacun && $pnr($p) !== '' ? ', PNR ' . $pnr($p) : ''),
            'prix' => $prix[$p->id]])->values()->all();
    }

    private static function parPassager(array $passagers): array
    {
        return array_map(fn ($p) => self::ligne(null, '- ' . $p['nom'], null, true, $p['prix'], 1, $p['prix']), $passagers);
    }

    /** « Kadiatou MARA » */
    private static function nom(?string $prenom, ?string $nom): string
    {
        return trim(trim((string) $prenom) . ' ' . mb_strtoupper(trim((string) $nom)));
    }

    private static function ligne(?string $ref, string $texte, ?string $sous, bool $gras, ?float $pu = null, ?int $qte = null, ?float $montant = null, ?float $tva = null): array
    {
        $sous = $sous !== null && $sous !== '' ? mb_strtoupper(mb_substr($sous, 0, 1)) . mb_substr($sous, 1) : null;

        return compact('ref', 'texte', 'sous', 'gras', 'pu', 'qte', 'montant', 'tva');
    }
}
