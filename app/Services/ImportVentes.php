<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Reservation;
use App\Support\ClientFilters;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Import de ventes depuis un fichier Excel : l'état des ventes de l'agence (colonnes fixes)
 * ou le modèle Hironda (colonnes reconnues par leur titre). Une vente déjà connue (même
 * voyageur et même PNR, ou même jour s'il n'y a pas de PNR) n'est jamais recréée, même si le
 * fichier a été corrigé entre-temps ; une vente mise à la corbeille n'est pas ressuscitée.
 * Les ventes importées sont confirmées sans facture : l'agence dit ensuite ce qui est payé
 * (Ventes sans facture). Les colonnes de paiement ne deviennent jamais des paiements.
 * Une ligne de visa devient une demande de visa (un demandeur, le voyageur), elle aussi sans facture.
 */
class ImportVentes
{
    public const MINIMUM = 1000;

    /** Colonnes du modèle Hironda, dans l'ordre du fichier à télécharger. */
    public const MODELE = ['Date de vente', 'Client (qui paie)', 'Téléphone', 'Voyageur', 'Type', 'Trajet ou libellé', 'PNR', 'Date de départ', "Prix d'achat", 'Frais', 'Prix de vente', 'Déjà payé'];

    public array $bilan = ['nouvelles' => 0, 'visas' => 0, 'connues' => 0, 'corrigees' => 0, 'supprimees' => 0, 'a_verifier' => [], 'etats' => []];

    /** Une ligne de visa : le mot « visa » dans le trajet (hors assurance) ou dans le type. */
    public static function estVisa(array $l): bool
    {
        return (preg_match('/visa/i', (string) $l['itin']) && ! $l['assurance']) || preg_match('/visa/i', (string) ($l['type_inconnu'] ?? ''));
    }

    /** Le pays d'une ligne de visa : son libellé sans le mot « visa » (« VISA FRANCE » donne « France »). */
    public static function pays(?string $itin): string
    {
        $s = preg_replace('/\b(e-?)?visas?\b/iu', ' ', (string) $itin);
        $s = trim(preg_replace('/\s+/u', ' ', $s), " \t-:,/.");

        return $s !== '' ? mb_substr(mb_convert_case(mb_strtolower($s), MB_CASE_TITLE), 0, 150) : 'Non précisé';
    }

    /** Cellule d'argent : « 497,000 », « 1.005.600 », « 12 500 » ou un nombre. */
    public static function montant($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return round((float) $v, 2);
        }
        $s = preg_replace('/[^\d,.\-]/u', '', (string) $v);
        if (preg_match('/^-?\d{1,3}([.,]\d{3})+$/', $s)) {
            return (float) preg_replace('/[.,]/', '', $s);
        }
        $s = str_replace(',', '.', $s);

        return is_numeric($s) ? round((float) $s, 2) : null;
    }

    /** « 3/2 » est le 3 février ; un nombre est une date Excel. L'année manquante est celle du fichier. */
    public static function date($v, int $annee): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            $v = $v->format('Y-m-d');
        } elseif (is_numeric($v) && $v > 366) {
            $v = ExcelDate::excelToDateTimeObject((float) $v)->format('Y-m-d');
        }
        $s = trim((string) $v);
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#(\d{1,2})/(\d{1,2})(?:/(\d{2,4}))?$#', $s, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0)];
            $y = $y === 0 ? $annee : ($y < 100 ? $y + 2000 : $y);
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) && $y >= 2015 && $y <= now()->year + 1 ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    public static function cleNom(?string $s): string
    {
        $m = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii((string) $s)), -1, PREG_SPLIT_NO_EMPTY);
        sort($m);

        return implode(' ', $m);
    }

    private static function titre($v): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii((string) $v))));
    }

    /** @return string[] noms des feuilles du classeur */
    public static function feuilles(string $chemin): array
    {
        return IOFactory::createReaderForFile($chemin)->listWorksheetNames($chemin);
    }

    /**
     * @return array{format: string, lignes: array<int, array>} format « etat » (état des ventes) ou « modele »
     * @throws \InvalidArgumentException fichier illisible ou colonnes manquantes
     */
    public static function lire(string $chemin, int $annee, ?string $feuille = null): array
    {
        try {
            $classeur = IOFactory::load($chemin);
        } catch (\Throwable) {
            throw new \InvalidArgumentException("Ce fichier ne s'ouvre pas : enregistrez-le au format Excel (.xlsx) et réessayez.");
        }
        $sh = $feuille ? $classeur->getSheetByName($feuille) : $classeur->getActiveSheet();
        if (! $sh) {
            throw new \InvalidArgumentException("Feuille introuvable : {$feuille}");
        }
        $val = function (?string $c, int $i) use ($sh) {
            if (! $c) {
                return null;
            }
            try {
                $v = $sh->getCell($c . $i)->getCalculatedValue();
            } catch (\Throwable) {
                $v = $sh->getCell($c . $i)->getOldCalculatedValue();
            }

            return is_string($v) ? trim($v) : $v;
        };

        // La ligne de titres contient « Date » et au moins deux autres titres connus
        // (un « Date du jour » dans l'en-tête du document ne compte pas)
        $nbCol = min(30, Coordinate::columnIndexFromString($sh->getHighestDataColumn()));
        $connus = ['client', 'payeur', 'voyageur', 'passager', 'pnr', 'reference', 'prix', 'vente', 'total', 'montant', 'trajet', 'itineraire'];
        $debut = null;
        $titres = [];
        for ($i = 1; $i <= min(40, $sh->getHighestDataRow()) && ! $debut; $i++) {
            $ligne = array_map(fn ($k) => self::titre($val(Coordinate::stringFromColumnIndex($k), $i)), range(1, $nbCol));
            $aDate = (bool) array_filter($ligne, fn ($t) => str_starts_with($t, 'date'));
            $autres = count(array_filter($ligne, fn ($t) => $t !== '' && ! str_starts_with($t, 'date') && array_filter($connus, fn ($m) => str_contains($t, $m))));
            if ($aDate && $autres >= 2) {
                $debut = $i;
            }
        }
        if (! $debut) {
            throw new \InvalidArgumentException('Ligne de titres introuvable : une colonne doit s\'appeler « Date » (ou « Date de vente »).');
        }
        for ($k = 1; $k <= $nbCol; $k++) {
            $c = Coordinate::stringFromColumnIndex($k);
            $titres[$c] = self::titre($val($c, $debut));
        }

        // L'état des ventes de l'agence : colonnes fixes, paiements sur deux lignes de sous-titres
        $etat = (bool) array_filter($titres, fn ($t) => str_contains($t, 'vente ttc')) && (bool) array_filter($titres, fn ($t) => str_contains($t, 'reference billet'));
        if ($etat) {
            $col = ['date' => 'A', 'payeur' => 'C', 'tel' => 'D', 'benef' => 'E', 'itin' => 'F', 'pnr' => 'G', 'achat' => 'H', 'frais' => 'J', 'total' => 'K', 'type' => null, 'depart' => null, 'paye' => null];
            // Montant de chaque moyen de paiement (la colonne D.E porte une référence de document)
            $paiements = ['Espèces' => 'M', 'Chèque' => 'P', 'Avoir' => 'R', 'Crédit' => 'T'];
            $refDE = 'U';
        } else {
            // Les mots sont essayés dans l'ordre : le titre le plus précis l'emporte (« Prix de vente »
            // avant « vente »), et une colonne de date n'est jamais prise pour un montant
            $trouver = function (array $mots, array $sauf = []) use ($titres): ?string {
                foreach ($mots as $m) {
                    foreach ($titres as $c => $t) {
                        if ($t !== '' && str_contains($t, $m) && ! array_filter($sauf, fn ($s) => str_contains($t, $s))) {
                            return $c;
                        }
                    }
                }

                return null;
            };
            $col = [
                'date' => $trouver(['date'], ['depart']),
                'payeur' => $trouver(['client', 'payeur'], ['passager', 'benef', 'voyageur']),
                'tel' => $trouver(['telephone', 'whatsapp', 'contact', 'tel'], ['date']),
                'benef' => $trouver(['passager', 'benef', 'voyageur'], ['autres']),
                'type' => $trouver(['type']),
                'itin' => $trouver(['trajet', 'itineraire', 'libelle', 'prestation', 'destination']),
                'pnr' => $trouver(['pnr', 'reference'], ['date']),
                'depart' => $trouver(['depart']),
                'achat' => $trouver(["prix d'achat", 'achat'], ['date']),
                'frais' => $trouver(['frais', 'commission', 'marge'], ['date']),
                'total' => $trouver(['prix de vente', 'total', 'montant', 'vente'], ['date', 'achat', 'frais', 'paye']),
                'paye' => $trouver(['deja paye', 'paye', 'acompte', 'regle'], ['date']),
            ];
            $manque = array_keys(array_filter(['Date de vente' => $col['date'], 'Client (qui paie)' => $col['payeur'], 'Prix de vente' => $col['total']], fn ($c) => ! $c));
            if ($manque) {
                throw new \InvalidArgumentException('Colonnes introuvables : ' . implode(', ', $manque) . '. Partez du modèle à télécharger.');
            }
            $paiements = [];
            $refDE = null;
        }

        $lignes = [];
        $date = null;
        for ($i = $debut + 1; $i <= $sh->getHighestDataRow(); $i++) {
            $payeur = (string) $val($col['payeur'], $i);
            $benef = (string) $val($col['benef'], $i) ?: $payeur;
            if (($payeur === '' && $benef === '') || preg_match('/^total/i', $payeur ?: $benef)) {
                continue;
            }
            // Une date vide reprend celle de la ligne du dessus
            $date = self::date($val($col['date'], $i), $annee) ?? $date;
            $itin = (string) $val($col['itin'], $i);
            $typeBrut = self::titre($val($col['type'], $i));
            $assurance = str_contains($typeBrut, 'assur') || ($typeBrut === '' && (bool) preg_match('/assur/i', $itin));
            $inconnu = $typeBrut !== '' && ! $assurance && ! preg_match('/billet|avion|vol/', $typeBrut) ? (string) $val($col['type'], $i) : null;

            $ind = [];
            foreach ($paiements as $l => $c) {
                $x = $val($c, $i);
                $m = self::montant($x);
                if ($m !== null && $m > 0) {
                    $ind[] = $l . ' ' . number_format($m, 0, ',', ' ');
                } elseif ($m === null && is_string($x) && $x !== '' && ! str_starts_with($x, '#')) {
                    $ind[] = "{$l} {$x}";
                }
            }
            if ($refDE && ($x = $val($refDE, $i)) !== null && $x !== '' && ! str_starts_with((string) $x, '#')) {
                $ind[] = "D.E réf. {$x}";
            }
            if (($p = self::montant($val($col['paye'], $i))) && $p > 0) {
                $ind[] = 'Déjà payé ' . number_format($p, 0, ',', ' ');
            }

            $lignes[] = ['ligne' => $i, 'date' => $date, 'payeur' => $payeur ?: $benef, 'tel' => trim((string) $val($col['tel'], $i)), 'benef' => $benef, 'itin' => $itin,
                'pnr' => strtoupper(trim((string) $val($col['pnr'], $i))), 'depart' => self::date($val($col['depart'], $i), $annee),
                'achat' => self::montant($val($col['achat'], $i)), 'frais' => self::montant($val($col['frais'], $i)), 'total' => self::montant($val($col['total'], $i)),
                'assurance' => $assurance, 'type_inconnu' => $inconnu, 'indication' => $ind ? mb_substr(implode(', ', $ind), 0, 160) : null];
        }

        return ['format' => $etat ? 'etat' : 'modele', 'lignes' => $lignes];
    }

    public function importer(array $lignes, int $agenceId, string $source, bool $ecrire): array
    {
        $lignes = array_map(fn ($l) => $l + ['tel' => '', 'depart' => null, 'type_inconnu' => null, 'indication' => null], $lignes);
        $connues = $this->ventesConnues();
        $clos = Clotures::moisClos($agenceId);
        $visas = null;
        $trouvees = [];
        $cles = array_map(fn ($l) => self::cle($l['pnr'], $l['date'], self::cleNom($l['benef'])), $lignes);
        // Le même montant d'abord, puis ce qui reste : deux ventes d'un même voyageur ne se confondent pas
        foreach ([true, false] as $exact) {
            foreach ($lignes as $k => $l) {
                if (isset($trouvees[$k])) {
                    continue;
                }
                foreach ($connues[$cles[$k]] ?? [] as $i => $r) {
                    if (! $exact || abs((float) $r->montant_total - (float) $l['total']) < 1) {
                        $trouvees[$k] = $r;
                        unset($connues[$cles[$k]][$i]);
                        break;
                    }
                }
            }
        }
        foreach ($lignes as $k => $l) {
            $existante = $trouvees[$k] ?? null;
            // Un mois clôturé ne reçoit ni nouvelle vente ni correction par un fichier
            if ($l['date'] && in_array($m = substr($l['date'], 0, 7), $clos, true)
                && (! $existante || (! $existante->trashed() && $l['total'] && abs((float) $existante->montant_total - $l['total']) >= 1))) {
                $this->aVerifier($l, 'le mois ' . Clotures::de($m) . ' est clôturé : un responsable peut le rouvrir');
                continue;
            }
            if (! $l['date'] || ! $l['total'] || $l['total'] < self::MINIMUM) {
                if (! $existante) {
                    $this->aVerifier($l, ! $l['date'] ? 'date illisible' : 'montant absent ou trop petit (' . ($l['total'] ?? 'vide') . ')');
                }
                continue;
            }
            if (! $existante && self::estVisa($l)) {
                $visas ??= $this->visasConnus();
                $this->visa($l, $agenceId, $ecrire, $visas);
                continue;
            }
            if (! $existante && $l['type_inconnu']) {
                $this->aVerifier($l, "type « {$l['type_inconnu']} » : seuls les billets, les assurances et les visas s'importent, à saisir dans Réservations");
                continue;
            }
            if (! $existante) {
                $this->bilan['nouvelles']++;
                $this->bilan['etats'][$l['ligne']] = 'nouvelle';
                $ecrire && DB::transaction(fn () => $this->creer($l, $agenceId, $source));
                continue;
            }
            if ($existante->trashed()) {
                $this->bilan['supprimees']++;
                $this->bilan['etats'][$l['ligne']] = 'corbeille';
                continue;
            }
            $this->bilan['connues']++;
            $this->bilan['etats'][$l['ligne']] = 'connue';
            if ($ecrire && $l['indication'] && ! $existante->import_paiement) {
                $existante->forceFill(['import_paiement' => $l['indication']])->saveQuietly();
            }
            if (abs((float) $existante->montant_total - $l['total']) >= 1) {
                $this->corriger($existante, $l, $ecrire);
            }
        }

        return $this->bilan;
    }

    /** Une ligne de visa : déjà là (même demandeur, même jour), ou une demande de visa à créer. */
    private function visa(array $l, int $agenceId, bool $ecrire, array &$connus): void
    {
        $cle = self::cle(null, $l['date'], self::cleNom($l['benef']));
        $liste = $connus[$cle] ?? [];
        // Le même montant d'abord : deux visas d'un même voyageur le même jour ne se confondent pas
        $i = array_key_first(array_filter($liste, fn (DemandeVisa $v) => abs((float) $v->montant_total - (float) $l['total']) < 1)) ?? array_key_first($liste);
        if ($i === null) {
            $this->bilan['nouvelles']++;
            $this->bilan['visas']++;
            $this->bilan['etats'][$l['ligne']] = 'nouvelle';
            $ecrire && DB::transaction(fn () => $this->creerVisa($l, $agenceId));

            return;
        }
        $v = $liste[$i];
        unset($connus[$cle][$i]);
        if ($v->trashed()) {
            $this->bilan['supprimees']++;
            $this->bilan['etats'][$l['ligne']] = 'corbeille';

            return;
        }
        $this->bilan['connues']++;
        $this->bilan['etats'][$l['ligne']] = 'connue';
        if (abs((float) $v->montant_total - (float) $l['total']) >= 1) {
            $this->aVerifier($l, "{$v->reference} vaut " . number_format((float) $v->montant_total, 0, ',', ' ') . ' dans Demandes de visa');
        }
    }

    private function corriger(Reservation $r, array $l, bool $ecrire): void
    {
        // Une vente saisie ou modifiée à la main dans l'application n'est pas réécrite par un fichier
        if (! str_contains((string) $r->notes, 'Import')) {
            $this->aVerifier($l, "{$r->reference} vaut " . number_format((float) $r->montant_total, 0, ',', ' ') . ' dans l\'application');

            return;
        }
        try {
            // Le total du fichier est celui payé : la TVA d'une vente qui en a est retirée, le modèle la rajoute
            $ecrire && DB::transaction(fn () => $r->update(['montant_total' => $l['total'] - \App\Support\Tva::sur((float) ($l['frais'] ?? 0), $r->tva_taux), 'montant_sous_total' => $l['achat'] ?? $l['total'], 'montant_taxes' => $l['frais'] ?? 0]));
            $this->bilan['corrigees']++;
            $this->bilan['etats'][$l['ligne']] = 'corrigee';
        } catch (HttpResponseException $e) {
            $this->aVerifier($l, $e->getResponse()->getData()->message ?? 'montant refusé');
        }
    }

    private function aVerifier(array $l, string $raison): void
    {
        $this->bilan['a_verifier'][] = ['ligne' => $l['ligne'], 'client' => $l['payeur'], 'raison' => $raison];
        $this->bilan['etats'][$l['ligne']] = 'a_verifier';
    }

    private static function cle(?string $pnr, ?string $date, string $nom): string
    {
        $pnr = strtoupper(trim((string) $pnr));

        return ($pnr !== '' && $pnr !== '-' ? $pnr : $date) . '|' . $nom;
    }

    /** Toutes les ventes de l'agence, corbeille comprise ; les vivantes d'abord. */
    private function ventesConnues(): array
    {
        $out = [];
        Reservation::withTrashed()->with(['client' => fn ($q) => $q->withTrashed(), 'participants', 'flightDetails'])
            // Les doubles retirés ne comptent pas : leur vente gardée suffit
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhereNull('notes')->orWhere('notes', 'not like', '%Double de %'))
            ->orderByRaw('deleted_at is not null')->orderBy('id')->get()
            ->each(function (Reservation $r) use (&$out) {
                $p = $r->participants->sortBy('id')->first();
                $benef = $p ? trim("{$p->prenom} {$p->nom}") : trim("{$r->client?->prenom} {$r->client?->nom}");
                $out[self::cle($r->flightDetails?->pnr, $r->created_at?->toDateString(), self::cleNom($benef))][] = $r;
            });

        return $out;
    }

    /** Toutes les demandes de visa de l'agence, corbeille comprise, par jour et premier demandeur. */
    private function visasConnus(): array
    {
        $out = [];
        DemandeVisa::withTrashed()->with(['client' => fn ($q) => $q->withTrashed(), 'demandeurs'])
            ->orderByRaw('deleted_at is not null')->orderBy('id')->get()
            ->each(function (DemandeVisa $v) use (&$out) {
                $d = $v->demandeurs->first();
                $benef = $d ? trim("{$d->prenom} {$d->nom}") : trim("{$v->client?->prenom} {$v->client?->nom}");
                $out[self::cle(null, $v->created_at?->toDateString(), self::cleNom($benef))][] = $v;
            });

        return $out;
    }

    /** Le client qui paie : reconnu par son téléphone, sinon par son nom ; créé s'il est nouveau. */
    private function client(array $l, int $agenceId): Client
    {
        $tel = ClientFilters::cleTelephone($l['tel']);
        $cleNom = self::cleNom($l['payeur']);
        $clients = Client::query()->get(['id', 'nom', 'prenom', 'telephone']);
        $c = ($tel ? $clients->first(fn ($c) => ClientFilters::cleTelephone($c->telephone) === $tel) : null)
            ?? $clients->first(fn ($c) => self::cleNom("{$c->prenom} {$c->nom}") === $cleNom);
        if ($c) {
            if ($tel && ! $c->telephone) {
                $c->forceFill(['telephone' => mb_substr($l['tel'], 0, 30)])->save();
            }

            return $c;
        }

        return Client::create(['agency_id' => $agenceId, 'nom' => mb_substr($l['payeur'], 0, 100), 'telephone' => $tel ? mb_substr($l['tel'], 0, 30) : null, 'pays' => 'Sénégal']);
    }

    private function creer(array $l, int $agenceId, string $source): void
    {
        $type = $l['assurance'] ? Reservation::TYPE_ASSURANCE : Reservation::TYPE_BILLET_AVION;
        $client = $this->client($l, $agenceId);
        $base = $l['pnr'] !== '' && $l['pnr'] !== '-' ? $l['pnr'] : strtoupper(($l['assurance'] ? 'ASS-' : 'VTE-') . str_replace('-', '', $l['date']));
        $ref = $base;
        for ($i = 2; Reservation::withoutGlobalScopes()->where('reference', $ref)->exists(); $i++) {
            $ref = "{$base}-{$i}";
        }
        $r = new Reservation();
        $r->timestamps = false;
        $r->forceFill(['agency_id' => $agenceId, 'client_id' => $client->id, 'type' => $type, 'reference' => $ref, 'statut' => Reservation::STATUT_CONFIRME, 'nombre_personnes' => 1,
            'montant_sous_total' => $l['achat'] ?? $l['total'], 'montant_taxes' => $l['frais'] ?? max(0, $l['total'] - ($l['achat'] ?? $l['total'])), 'montant_total' => $l['total'], 'notes' => 'Import Excel', 'import_source' => $source,
            'import_hash' => Str::random(10), 'import_paiement' => $l['indication'], 'created_at' => Carbon::parse($l['date']), 'updated_at' => now()])->saveQuietly();
        $r->timestamps = true;
        $mots = preg_split('/\s+/', $l['benef'], -1, PREG_SPLIT_NO_EMPTY);
        $nom = array_pop($mots) ?? $l['benef'];
        $pnr = ! $l['assurance'] && $l['pnr'] && $l['pnr'] !== '-' ? mb_substr($l['pnr'], 0, 50) : null;
        $p = $r->participants()->create(['role' => $l['assurance'] ? 'beneficiary' : 'passenger', 'nom' => $nom, 'prenom' => $mots ? implode(' ', $mots) : null, 'pnr' => $pnr]);
        if ($l['assurance']) {
            $r->assuranceDetails()->create(['libelle' => mb_substr($l['itin'] ?: 'Assurance', 0, 150), 'date_debut' => $l['depart'] ?? $l['date']]);
        } else {
            $r->forceFill(['passenger_id' => $p->id])->saveQuietly();
            $villes = array_values(array_filter(preg_split('/[\s\-]+/', $l['itin'])));
            $r->flightDetails()->create(['ville_depart' => $villes[0] ?? null, 'ville_arrivee' => $villes[1] ?? ($l['itin'] ?: null), 'date_depart' => $l['depart'] ?? $l['date'], 'pnr' => $l['pnr'] && $l['pnr'] !== '-' ? $l['pnr'] : null]);
        }
        ReservationDepenseService::sync($r->fresh());
        // Pas de facture automatique : l'agence dit d'abord ce qui est payé (Réservations sans facture)
    }

    /**
     * Demande de visa d'une ligne du fichier : à la date de la vente, sans facture, le voyageur
     * pour seul demandeur. Le prix d'achat devient les frais consulaires, le reste les frais de
     * service, si bien que le total reste celui du fichier.
     */
    private function creerVisa(array $l, int $agenceId): void
    {
        $client = $this->client($l, $agenceId);
        $total = (float) $l['total'];
        $consulaires = $l['achat'] !== null && $l['achat'] > 0 && $l['achat'] <= $total ? (float) $l['achat'] : $total;
        $prefixe = (Agency::find($agenceId)?->ref_prefix ?? 'UT') . '-VIS-' . Carbon::parse($l['date'])->format('ymd') . '-';
        $dernier = DemandeVisa::withoutGlobalScopes()->withTrashed()->where('reference', 'like', $prefixe . '%')->orderByDesc('reference')->value('reference');
        $n = $dernier && preg_match('/-(\d{3,})$/', $dernier, $m) ? (int) $m[1] + 1 : 1;

        $v = new DemandeVisa();
        $v->timestamps = false;
        $v->forceFill(['agency_id' => $agenceId, 'client_id' => $client->id, 'reference' => $prefixe . str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'pays_destination' => self::pays($l['itin']), 'statut' => DemandeVisa::STATUT_CONSTITUTION, 'date_voyage' => $l['depart'],
            'frais_consulaires' => $consulaires, 'frais_service' => round($total - $consulaires, 2), 'montant_total' => $total, 'montant_tva' => 0,
            'notes' => mb_substr('Import Excel' . ($l['indication'] ? ". Paiement noté : {$l['indication']}" : ''), 0, 500),
            'created_at' => Carbon::parse($l['date']), 'updated_at' => now()])->saveQuietly();
        $v->timestamps = true;

        $mots = preg_split('/\s+/', $l['benef'], -1, PREG_SPLIT_NO_EMPTY);
        $nom = array_pop($mots) ?? $l['benef'];
        $v->demandeurs()->create(['agency_id' => $agenceId, 'position' => 0, 'nom' => mb_substr($nom, 0, 100), 'prenom' => $mots ? mb_substr(implode(' ', $mots), 0, 100) : null]);
    }
}
