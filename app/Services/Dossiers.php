<?php

namespace App\Services;

use App\Support\Createur;
use App\Models\Agency;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Dossier;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Support\FactureFilters;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dossiers clients : regrouper les achats d'un même client.
 *
 * Un dossier rassemble les réservations, demandes de visa et inscriptions d'un même client.
 * Chaque élément garde sa facture et ses paiements ; le dossier additionne, avec la même
 * règle que partout ailleurs (FactureFilters : facturé, hors brouillon et annulé, moins reçu).
 * Sa facture unique, si l'agence la crée, regroupe ces factures (voir FactureDossier) sans
 * rien changer à ces totaux.
 */
class Dossiers
{
    public const TYPES = ['reservation', 'visa', 'inscription'];
    private const NATURES = ['billet_avion' => "Billet d'avion", 'assurance' => 'Assurance', 'hotel' => 'Hôtel', 'voiture' => 'Voiture', 'evisa' => 'Visa', 'forfait' => 'Forfait', 'evenement' => 'Événement'];
    private const AVEC_RESA = ['flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails', 'factures.paiements'];

    /** Charge en une fois tout ce qu'il faut pour les éléments et les totaux. */
    public static function charger(Dossier|EloquentCollection $d): void
    {
        $d->load([
            'client' => fn ($q) => $q->select('id', 'nom', 'prenom', 'telephone', 'email', 'deleted_at'),
            ...array_map(fn ($r) => "reservations.{$r}", self::AVEC_RESA),
            'visas.factures.paiements',
            'inscriptions.depart.voyage', 'inscriptions.factures.paiements',
        ]);
    }

    /** Éléments du dossier : les actifs d'abord, du départ le plus proche au plus lointain. */
    public static function elements(Dossier $d): Collection
    {
        return collect()
            ->concat($d->reservations->map(fn (Reservation $r) => self::deReservation($r)))
            ->concat($d->visas->map(fn (DemandeVisa $v) => self::deVisa($v)))
            ->concat($d->inscriptions->map(fn (Inscription $i) => self::deInscription($i)))
            ->sortBy(fn ($e) => ($e['annule'] ? '1' : '0') . ($e['date'] ?? '9999-12-31') . $e['reference'])
            ->values();
    }

    public static function resume(Dossier $d, bool $avecElements = false): array
    {
        $elements = self::elements($d);
        $actifs = $elements->where('annule', false);
        $facture = $avecElements ? $d->factureActive() : null;
        $paye = $facture ? FactureDossier::paye($facture) : 0.0;

        return [
            'id'         => $d->id,
            'reference'  => $d->reference,
            'titre'      => $d->titre,
            'notes'      => $d->notes,
            'client_id'  => $d->client_id,
            'client'     => $d->client?->only(['id', 'nom', 'prenom', 'telephone', 'email', 'deleted_at']),
            'created_at' => $d->created_at?->toIso8601String(),
            'createur'   => Createur::de($d),
            // « 2 billets, 1 visa » : de quoi reconnaître le dossier dans une liste
            'contenu'    => $actifs->countBy('sous_type')->all(),
            'totaux'     => self::totaux($elements),
        ] + ($avecElements ? [
            'elements' => $elements->all(),
            // La facture unique du dossier, s'il y en a une
            'facture'  => $facture ? [
                'id' => $facture->id, 'numero' => $facture->numero, 'date' => $facture->date_facture?->toDateString(),
                'total' => round((float) $facture->montant_total, 2), 'paye' => round($paye, 2),
                'reste' => round(max(0, (float) $facture->montant_total - $paye), 2), 'etat' => FactureFilters::etatDe($facture, $paye),
                'lignes' => \App\Models\Facture::where('groupe_id', $facture->id)->whereNotIn('statut', FactureFilters::INACTIVES)->count(),
                'echeancier' => Echeancier::resume($facture, $paye),
            ] : null,
            // Achats facturés qui pourraient rejoindre une facture du dossier
            'a_regrouper' => $facture ? 0 : FactureDossier::aRegrouper($d)->count()
                + $elements->where('sans_facture', true)->where('type', 'reservation')->count(),
        ] : []);
    }

    public static function totaux(Collection $elements): array
    {
        $sans = $elements->where('sans_facture', true);
        $devis = $elements->where('devis', true);

        return [
            'elements'     => $elements->count(),
            'actifs'       => $elements->where('annule', false)->count(),
            'facture'      => round((float) $elements->sum('facture_montant'), 2),
            'paye'         => round((float) $elements->sum('paye'), 2),
            'reste'        => round((float) $elements->sum('reste'), 2),
            'sans_facture' => ['nombre' => $sans->count(), 'montant' => round((float) $sans->sum('montant'), 2)],
            'devis'        => ['nombre' => $devis->count(), 'montant' => round((float) $devis->sum('montant'), 2)],
            'premier_depart' => $elements->where('annule', false)->pluck('date')->filter()->min(),
        ];
    }

    // ── Éléments ─────────────────────────────────────────────────────────────

    public static function deReservation(Reservation $r): array
    {
        $v = $r->flightDetails;
        [$libelle, $date] = match ($r->type) {
            'billet_avion' => [trim(implode(' - ', array_filter([$v?->ville_depart, $v?->ville_arrivee]))) ?: (string) $v?->compagnie, $v?->date_depart],
            'hotel'        => [(string) $r->hotelDetails?->etablissement, $r->hotelDetails?->date_arrivee],
            'voiture'      => [(string) $r->carDetails?->vehicule, $r->carDetails?->date_prise],
            'assurance'    => [(string) $r->assuranceDetails?->libelle, $r->assuranceDetails?->date_debut],
            default        => ['', null],
        };

        return self::ligne('reservation', $r->id, $r->reference, $r->type, self::NATURES[$r->type] ?? (string) $r->type, $libelle,
            $date ?? $r->date_depart, (string) $r->statut, $r->statut === Reservation::STATUT_ANNULE, $r->statut === Reservation::STATUT_EN_ATTENTE,
            (float) $r->montant_total, $r->factures, "/reservations/{$r->id}",
            // Même règle que « Réservations sans facture »
            $r->statut === Reservation::STATUT_CONFIRME && (float) $r->montant_total > 0, $r->created_at);
    }

    public static function deVisa(DemandeVisa $d): array
    {
        return self::ligne('visa', $d->id, $d->reference, 'visa', 'Visa', trim('Visa ' . $d->pays_destination), $d->date_voyage, (string) $d->statut,
            $d->statut === DemandeVisa::STATUT_ANNULE, false, (float) $d->montant_total, $d->factures, "/visas/{$d->id}", false, $d->created_at);
    }

    public static function deInscription(Inscription $i): array
    {
        $annulee = $i->statut === Inscription::ANNULEE;

        return self::ligne('inscription', $i->id, $i->reference, 'voyage', 'Voyage', (string) ($i->depart?->voyage?->nom ?? 'Voyage'), $i->depart?->date_depart,
            (string) $i->statut, $annulee, $i->statut === Inscription::ATTENTE, (float) ($annulee ? $i->montant_du : $i->montant_total),
            $i->factures, "/inscriptions/{$i->id}", false, $i->created_at);
    }

    private static function ligne(string $type, int $id, ?string $reference, string $sousType, string $nature, string $libelle, $date, string $statut,
        bool $annule, bool $devis, float $montant, Collection $factures, string $lien, bool $doitEtreFacture, $creeLe): array
    {
        $actives = $factures->reject(fn ($f) => in_array($f->statut, FactureFilters::INACTIVES, true));
        [$facture, $paye, $reste] = [0.0, 0.0, 0.0];
        foreach ($actives as $f) {
            $recu = (float) $f->paiements->where('statut', 'recu')->sum('montant');
            $facture += (float) $f->montant_total;
            $paye += $recu;
            $reste += max(0, (float) $f->montant_total - $recu);
        }
        $principale = $actives->sortByDesc('id')->first() ?? $factures->where('statut', 'brouillon')->sortByDesc('id')->first();

        return [
            'type'            => $type,
            'id'              => $id,
            'reference'       => (string) $reference,
            'sous_type'       => $sousType,
            'nature'          => $nature,
            'libelle'         => $libelle,
            'date'            => $date ? Carbon::parse($date)->toDateString() : null,
            'statut'          => $statut,
            'annule'          => $annule,
            'devis'           => $devis,
            'montant'         => round($montant, 2),
            'facture'         => $principale ? ['id' => $principale->id, 'numero' => $principale->numero, 'statut' => $principale->statut] : null,
            'facture_montant' => round($facture, 2),
            'paye'            => round($paye, 2),
            'reste'           => round($reste, 2),
            'sans_facture'    => $doitEtreFacture && $factures->where('statut', '!=', 'annule')->isEmpty(),
            'lien'            => $lien,
            'cree_le'         => $creeLe ? Carbon::parse($creeLe)->toDateString() : null,
        ];
    }

    // ── Rattacher, retirer, créer ────────────────────────────────────────────

    /**
     * Retrouve les éléments dans l'agence courante.
     *
     * @param  array<int, array{type: string, id: int}>  $liste
     * @return array<int, Reservation|DemandeVisa|Inscription>
     */
    public static function trouver(array $liste): array
    {
        $out = [];
        foreach ($liste as $e) {
            $classe = match ($e['type'] ?? null) {
                'reservation' => Reservation::class, 'visa' => DemandeVisa::class, 'inscription' => Inscription::class, default => null,
            };
            $m = $classe ? $classe::query()->find((int) ($e['id'] ?? 0)) : null;
            if (! $m) {
                throw ValidationException::withMessages(['elements' => "Un des éléments choisis n'existe plus."]);
            }
            $out[] = $m;
        }

        return $out;
    }

    /** Un dossier ne regroupe que les achats de son client ; un élément déjà ailleurs change de dossier. */
    public static function rattacher(Dossier $d, array $liste): int
    {
        return DB::transaction(function () use ($d, $liste) {
            $n = 0;
            foreach (self::trouver($liste) as $m) {
                if ((int) $m->client_id !== (int) $d->client_id) {
                    throw ValidationException::withMessages(['elements' => ($m->reference ?: 'Cet élément') . " est au nom d'un autre client : un dossier ne regroupe que les achats de son client."]);
                }
                if ((int) $m->dossier_id === (int) $d->id) {
                    continue;
                }
                // Sans passer par les événements du modèle : rien d'autre ne doit bouger
                $m->newQuery()->whereKey($m->getKey())->update(['dossier_id' => $d->id]);
                $m->dossier_id = $d->id;
                // Sa facture quitte la facture de l'ancien dossier, et rejoint celle du nouveau
                FactureDossier::apresRattachement($m);
                $n++;
            }

            return $n;
        });
    }

    public static function retirer(Dossier $d, string $type, int $id): void
    {
        [$m] = self::trouver([['type' => $type, 'id' => $id]]);
        abort_unless((int) $m->dossier_id === (int) $d->id, 404, "Cet élément n'est pas dans ce dossier.");
        DB::transaction(function () use ($m) {
            $m->newQuery()->whereKey($m->getKey())->update(['dossier_id' => null]);
            $m->dossier_id = null;
            FactureDossier::apresRattachement($m);
        });
    }

    public static function creer(Client $client, ?string $titre, ?string $notes, array $elements, ?int $userId): Dossier
    {
        for ($essai = 1; ; $essai++) {
            try {
                return DB::transaction(function () use ($client, $titre, $notes, $elements, $userId) {
                    $d = Dossier::create(['agency_id' => $client->agency_id, 'client_id' => $client->id, 'reference' => self::reference((int) $client->agency_id),
                        'titre' => $titre, 'notes' => $notes, 'created_by' => $userId]);
                    if ($elements) {
                        self::rattacher($d, $elements);
                        if (! $titre) {
                            self::charger($d);
                            $d->forceFill(['titre' => self::titreAuto(self::elements($d))])->saveQuietly();
                        }
                    }

                    return $d;
                });
            } catch (QueryException $e) {
                // Deux dossiers créés à la même seconde : on reprend avec le numéro suivant
                if ($essai >= 3 || ! str_contains($e->getMessage(), 'Duplicate')) {
                    throw $e;
                }
            }
        }
    }

    /** « Dakar - Paris, Terrou-Bi » à partir des éléments. */
    public static function titreAuto(Collection $elements): ?string
    {
        $t = $elements->where('annule', false)->pluck('libelle')->map(fn ($l) => trim((string) $l))->filter()->unique()->take(3)->implode(', ');

        return $t !== '' ? mb_substr($t, 0, 150) : null;
    }

    /** Référence « {PRÉFIXE}-DOS-{AAMMJJ}-{NNN} ». */
    public static function reference(int $agencyId): string
    {
        $prefixe = (Agency::find($agencyId)?->ref_prefix ?: 'UT') . '-DOS-' . now()->format('ymd') . '-';
        $last = Dossier::withoutGlobalScopes()->where('reference', 'like', $prefixe . '%')->orderByDesc('reference')->value('reference');
        $n = ($last && preg_match('/-(\d{3,})$/', $last, $m)) ? (int) $m[1] + 1 : 1;

        return $prefixe . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    // ── Regroupements proposés ───────────────────────────────────────────────

    /**
     * Achats d'un même client le même jour, hors dossier et hors annulés : souvent un seul
     * voyage (les billets d'une famille, un billet et son visa). Rien n'est regroupé seul :
     * l'agent accepte ou écarte chaque proposition.
     */
    public static function suggestions(int $limite = 30): array
    {
        $ignores = (array) (current_agency()?->regroupements_ignores ?? []);
        $groupes = self::groupes()->reject(fn ($g) => in_array($g->client_id . '|' . $g->jour, $ignores, true))->values();
        $retenus = $groupes->take($limite);
        if ($retenus->isEmpty()) {
            return ['total' => 0, 'groupes' => []];
        }

        $clients = $retenus->pluck('client_id')->unique()->all();
        $entre = [Carbon::parse($retenus->min('jour'))->startOfDay(), Carbon::parse($retenus->max('jour'))->endOfDay()];
        $cle = fn ($m) => $m->client_id . '|' . $m->created_at->toDateString();
        $elements = collect()
            ->concat(Reservation::query()->whereNull('dossier_id')->whereIn('statut', [Reservation::STATUT_CONFIRME, Reservation::STATUT_EN_ATTENTE])
                ->whereIn('client_id', $clients)->whereBetween('created_at', $entre)->with(self::AVEC_RESA)->get()
                ->map(fn ($r) => ['cle' => $cle($r)] + self::deReservation($r)))
            ->concat(DemandeVisa::query()->whereNull('dossier_id')->where('statut', '!=', DemandeVisa::STATUT_ANNULE)
                ->whereIn('client_id', $clients)->whereBetween('created_at', $entre)->with('factures.paiements')->get()
                ->map(fn ($v) => ['cle' => $cle($v)] + self::deVisa($v)))
            ->concat(Inscription::query()->whereNull('dossier_id')->where('statut', '!=', Inscription::ANNULEE)
                ->whereIn('client_id', $clients)->whereBetween('created_at', $entre)->with(['depart.voyage', 'factures.paiements'])->get()
                ->map(fn ($i) => ['cle' => $cle($i)] + self::deInscription($i)))
            ->groupBy('cle');
        $noms = Client::withTrashed()->whereIn('id', $clients)->get(['id', 'nom', 'prenom', 'telephone'])->keyBy('id');

        $out = [];
        foreach ($retenus as $g) {
            $k = $g->client_id . '|' . $g->jour;
            $els = collect($elements->get($k, []))->sortBy(fn ($e) => ($e['date'] ?? '9999-12-31') . $e['reference'])->values();
            if ($els->count() < 2) {
                continue;
            }
            $out[] = [
                'cle'     => $k,
                'jour'    => $g->jour,
                'client'  => $noms->get($g->client_id)?->only(['id', 'nom', 'prenom', 'telephone']),
                'titre'   => self::titreAuto($els),
                'montant' => round((float) $els->sum('montant'), 2),
                'elements' => $els->map(fn ($e) => array_diff_key($e, ['cle' => 1]))->all(),
            ];
        }

        return ['total' => $groupes->count(), 'groupes' => $out];
    }

    public static function nombreSuggestions(): int
    {
        $ignores = (array) (current_agency()?->regroupements_ignores ?? []);

        return self::groupes()->reject(fn ($g) => in_array($g->client_id . '|' . $g->jour, $ignores, true))->count();
    }

    public static function ignorer(string $cle): void
    {
        $a = current_agency();
        abort_unless($a && preg_match('/^\d+\|\d{4}-\d{2}-\d{2}$/', $cle), 422, 'Proposition inconnue.');
        $a->update(['regroupements_ignores' => array_slice(array_values(array_unique([...(array) ($a->regroupements_ignores ?? []), $cle])), -500)]);
    }

    /** (client, jour) qui ont au moins deux achats hors dossier, du plus récent au plus ancien. */
    private static function groupes(): Collection
    {
        $jour = 'client_id, date(created_at) as jour';
        $r = Reservation::query()->whereNull('dossier_id')->whereNotNull('client_id')
            ->whereIn('statut', [Reservation::STATUT_CONFIRME, Reservation::STATUT_EN_ATTENTE])->selectRaw($jour)->toBase();
        $v = DemandeVisa::query()->whereNull('dossier_id')->whereNotNull('client_id')->where('statut', '!=', DemandeVisa::STATUT_ANNULE)->selectRaw($jour)->toBase();
        $i = Inscription::query()->whereNull('dossier_id')->whereNotNull('client_id')->where('statut', '!=', Inscription::ANNULEE)->selectRaw($jour)->toBase();

        return DB::query()->fromSub($r->unionAll($v)->unionAll($i), 'x')
            ->selectRaw('client_id, jour, count(*) as n')->groupBy('client_id', 'jour')->havingRaw('count(*) >= 2')
            ->orderByDesc('jour')->orderBy('client_id')->get()
            ->map(function ($g) {
                $g->jour = Carbon::parse($g->jour)->toDateString();

                return $g;
            });
    }
}
