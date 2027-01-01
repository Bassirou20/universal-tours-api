<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ClotureMois;
use App\Models\DemandeVisa;
use App\Models\Depense;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Clôture des mois : une fois un mois vérifié par le comptable, plus rien de ce qui entre dans
 * ses comptes ne change (ventes, paiements, dépenses, factures). Seul un responsable le rouvre,
 * avec un motif. L'interdiction elle-même est posée par App\Observers\ClotureObserver.
 */
class Clotures
{
    /** @return array<int, string> mois clôturés de l'agence, AAAA-MM */
    public static function moisClos(int $agencyId): array
    {
        return ClotureMois::withoutGlobalScopes()->where('agency_id', $agencyId)->where('actif', true)->orderBy('mois')->pluck('mois')->all();
    }

    public static function estClos(?int $agencyId, $date): bool
    {
        $agencyId = $agencyId ?: Tenant::id();
        if (! $agencyId || ! $date) {
            return false;
        }

        return ClotureMois::withoutGlobalScopes()->where('agency_id', $agencyId)->where('actif', true)
            ->where('mois', Carbon::parse($date)->format('Y-m'))->exists();
    }

    /** « août 2026 » */
    public static function nom(string $mois): string
    {
        return Carbon::createFromFormat('Y-m-d', "{$mois}-01")->locale('fr')->translatedFormat('F Y');
    }

    /** « d'août 2026 », « de mars 2026 » */
    public static function de(string $mois): string
    {
        $nom = self::nom($mois);

        return (in_array(mb_substr($nom, 0, 1), ['a', 'o'], true) ? "d'" : 'de ') . $nom;
    }

    /** Refus clair : le mois, ce qui ne change plus, et qui peut le rouvrir. */
    public static function refuser($date, string $quoi): never
    {
        $mois = Carbon::parse($date)->format('Y-m');
        $responsable = in_array(auth()->user()?->role, [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN], true);
        EncaissementService::refus('Le mois ' . self::de($mois) . " est clôturé : {$quoi}. "
            . ($responsable ? 'Pour continuer, rouvrez ce mois dans « Compte de résultat ».' : 'Demandez à un responsable de rouvrir ce mois.'),
            ['code' => 'mois_clos', 'mois' => $mois]);
    }

    /**
     * Clôture un mois terminé et, si on le demande, tous ceux d'avant qui sont encore ouverts.
     *
     * @return Collection<int, ClotureMois>
     */
    public static function cloturer(int $agencyId, string $mois, bool $avant, ?int $userId): Collection
    {
        if ($mois >= now()->format('Y-m')) {
            EncaissementService::refus('Le mois ' . self::de($mois) . " n'est pas terminé : il se clôture à partir du " . Carbon::parse("{$mois}-01")->addMonth()->format('d/m/Y') . '.');
        }

        return DB::transaction(function () use ($agencyId, $mois, $avant, $userId) {
            // Deux clôtures en même temps : la seconde attend la première
            DB::table('agencies')->where('id', $agencyId)->lockForUpdate()->first(['id']);
            $clos = self::moisClos($agencyId);
            if (in_array($mois, $clos, true)) {
                EncaissementService::refus('Le mois ' . self::de($mois) . ' est déjà clôturé.');
            }
            $aFaire = $avant ? self::ouvertsAvant($mois, $clos)->push($mois) : collect([$mois]);
            $faits = collect();
            foreach ($aFaire->groupBy(fn (string $m) => substr($m, 0, 4)) as $annee => $lot) {
                $chiffres = CompteResultat::parMois((int) $annee);
                foreach ($lot as $m) {
                    $faits->push(ClotureMois::create(['agency_id' => $agencyId, 'mois' => $m, 'actif' => true, 'chiffres' => self::repere($chiffres[$m]),
                        'cloture_par' => $userId, 'cloture_le' => now()]));
                }
            }
            $premier = $faits->first()->mois;
            $quoi = $faits->count() > 1 ? 'Mois ' . self::de($premier) . ' à ' . self::nom($mois) . ' clôturés' : 'Mois ' . self::de($mois) . ' clôturé';
            ActivityLog::record('updated', $quoi, $faits->last());
            self::prevenir($quoi, "Les ventes, les paiements et les dépenses de cette période ne se modifient plus. Un responsable peut rouvrir un mois.", $mois);

            return $faits;
        });
    }

    public static function rouvrir(int $agencyId, string $mois, string $motif, ?int $userId): ClotureMois
    {
        return DB::transaction(function () use ($agencyId, $mois, $motif, $userId) {
            $c = ClotureMois::withoutGlobalScopes()->where('agency_id', $agencyId)->where('mois', $mois)->where('actif', true)->lockForUpdate()->first();
            if (! $c) {
                EncaissementService::refus('Le mois ' . self::de($mois) . " n'est pas clôturé.");
            }
            $c->update(['actif' => null, 'rouvert_par' => $userId, 'rouvert_le' => now(), 'motif_reouverture' => $motif]);
            ActivityLog::record('updated', 'Mois ' . self::de($mois) . " rouvert. Motif : {$motif}", $c);
            self::prevenir('Mois ' . self::de($mois) . ' rouvert', "Motif : {$motif}. Pensez à le clôturer à nouveau.", $mois);

            return $c;
        });
    }

    /** Mois d'avant encore ouverts, depuis la première vente ou dépense. @return Collection<int, string> */
    public static function ouvertsAvant(string $mois, array $clos): Collection
    {
        $premier = CompteResultat::premierMois();
        $out = collect();
        for ($d = Carbon::parse(($premier ?? $mois) . '-01'); $d->format('Y-m') < $mois; $d->addMonth()) {
            if (! in_array($d->format('Y-m'), $clos, true)) {
                $out->push($d->format('Y-m'));
            }
        }

        return $out;
    }

    /** Ce qu'il vaut mieux régler avant de clôturer ce mois ; rien n'empêche de le clôturer quand même. */
    public static function aVerifier(string $mois): array
    {
        $entre = [Carbon::parse("{$mois}-01")->startOfDay(), Carbon::parse("{$mois}-01")->endOfMonth()];
        $dates = [$entre[0]->toDateString(), $entre[1]->toDateString()];
        $sansFacture = fn ($q) => $q->whereDoesntHave('factures', fn ($f) => $f->where('statut', '!=', 'annule'));
        $resas = fn () => Reservation::query()->where('reservations.statut', Reservation::STATUT_CONFIRME)->whereBetween('reservations.created_at', $entre);
        $visas = fn () => DemandeVisa::query()->where('demandes_visa.statut', '!=', DemandeVisa::STATUT_ANNULE)->whereBetween('demandes_visa.created_at', $entre);
        $aRegler = Depense::query()->where('statut', 'en_attente')->whereBetween('date_depense', $dates)->selectRaw('COUNT(*) as n, COALESCE(SUM(montant), 0) as m')->toBase()->first();

        return [
            'sans_facture' => $sansFacture($resas())->count() + $sansFacture($visas())->count(),
            'sans_prix_achat' => CoutVente::sansDepenseReliee($resas(), 'reservations', 'reservation_id')->where('montant_total', '>', 0)->whereRaw(PrixAchat::SQL_INCONNU)->count()
                + CoutVente::sansDepenseReliee($visas(), 'demandes_visa', 'demande_visa_id')->where('montant_total', '>', 0)->whereRaw(PrixAchat::SQL_VISA_INCONNU)->count(),
            'depenses_a_regler' => ['nombre' => (int) $aRegler->n, 'montant' => (float) $aRegler->m],
        ];
    }

    /** Totaux gardés à la clôture : s'ils changent ensuite, la page le signale. */
    public static function repere(array $c): array
    {
        return ['ventes' => round($c['total_ventes'], 2), 'achats' => round($c['total_achats'], 2), 'charges' => round($c['total_charges'], 2), 'resultat' => round($c['resultat'], 2)];
    }

    public static function aChange(ClotureMois $c, array $chiffres): bool
    {
        $avant = $c->chiffres ?? [];

        return collect(self::repere($chiffres))->contains(fn ($v, $k) => isset($avant[$k]) && abs((float) $avant[$k] - $v) >= 1);
    }

    /** Responsables et comptables de l'agence, sauf celui qui vient d'agir. */
    private static function prevenir(string $titre, string $texte, string $mois): void
    {
        User::query()->where('agency_id', Tenant::id())->where('actif', 1)->whereIn('role', [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_COMPTABLE])
            ->when(auth()->id(), fn ($q, $id) => $q->whereKeyNot($id))->pluck('id')
            ->each(fn ($id) => NotificationService::notifyUser((int) $id, 'mois_cloture', $titre, $texte, '/resultat?annee=' . substr($mois, 0, 4)));
    }
}
