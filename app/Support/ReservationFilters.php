<?php

namespace App\Support;

use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Filtres partagés par la liste des réservations et son export Excel :
 * l'export reprend exactement ce que l'utilisateur voit à l'écran.
 */
class ReservationFilters
{
    /** Montant encaissé (paiements reçus sur les factures de la réservation). */
    public const SQL_PAYE = "(select coalesce(sum(p.montant), 0) from paiements p inner join factures f on f.id = p.facture_id
        where f.reservation_id = reservations.id and p.statut = 'recu')";

    /** Date de départ selon le type : vol, arrivée à l'hôtel, prise du véhicule, voyage (visa), début d'assurance. */
    public const SQL_DEPART = "coalesce(
        (select fd.date_depart from reservation_flight_details fd where fd.reservation_id = reservations.id limit 1),
        (select hd.date_arrivee from reservation_hotel_details hd where hd.reservation_id = reservations.id limit 1),
        (select cd.date_prise from reservation_car_details cd where cd.reservation_id = reservations.id limit 1),
        (select ed.date_voyage from reservation_evisa_details ed where ed.reservation_id = reservations.id limit 1),
        (select ad.date_debut from reservation_assurances ad where ad.reservation_id = reservations.id limit 1),
        reservations.date_depart)";

    /**
     * Applique les filtres de la requête. $sansStatut : pour calculer les
     * compteurs des puces (tous statuts, mêmes autres filtres).
     */
    public static function apply(Builder $q, Request $request, bool $sansStatut = false): Builder
    {
        $q->creePar($request->integer('cree_par') ?: null);
        if ($request->filled('client_id')) {
            $q->where('reservations.client_id', (int) $request->get('client_id'));
        }
        if (in_array($request->get('type'), Reservation::TYPES, true)) {
            $q->where('reservations.type', $request->get('type'));
        }
        if (! $sansStatut) {
            if (in_array($request->get('statut'), [Reservation::STATUT_EN_ATTENTE, Reservation::STATUT_CONFIRME, Reservation::STATUT_ANNULE], true)) {
                $q->where('reservations.statut', $request->get('statut'));
            }
            if ($request->boolean('impaye')) {
                self::impayees($q);
            }
            if ($request->boolean('sans_facture')) {
                self::sansFacture($q);
            }
        }
        if ($request->filled('month')) {
            try {
                $debut = Carbon::createFromFormat('Y-m', $request->get('month'))->startOfMonth();
                $q->whereBetween('reservations.created_at', [$debut, $debut->copy()->endOfMonth()]);
            } catch (\Throwable) {
                // format invalide : filtre ignoré
            }
        }
        if ($request->filled('date')) {
            try {
                $q->whereDate('reservations.created_at', Carbon::parse($request->get('date'))->toDateString());
            } catch (\Throwable) {
            }
        }
        if ($request->filled('search')) {
            self::search($q, (string) $request->get('search'));
        }
        return $q;
    }

    /** Reste dû sur les factures de la réservation (même règle partout : voir FactureFilters). */
    public static function sqlReste(): string
    {
        return FactureFilters::sqlResteDe('reservation_id', 'reservations.id');
    }

    /** Réservations dont une facture n'est pas entièrement payée. */
    public static function impayees(Builder $q): Builder
    {
        return $q->whereRaw(self::sqlReste() . ' > 0.5');
    }

    /** Confirmées, avec un prix, mais jamais facturées (reprises d'un ancien fichier, par exemple). */
    public static function sansFacture(Builder $q): Builder
    {
        return $q->where('reservations.statut', Reservation::STATUT_CONFIRME)->where('reservations.montant_total', '>', 0)
            ->whereRaw("not exists (select 1 from factures f where f.reservation_id = reservations.id and f.statut <> 'annule')");
    }

    /**
     * Recherche multi-mots : chaque mot doit se retrouver quelque part
     * (« Fatou Sarr », « Sarr Paris », un PNR, un passager, une ville,
     * un hôtel…). Un numéro de téléphone saisi avec des espaces est
     * cherché d'un seul tenant.
     */
    public static function search(Builder $q, string $term): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $chiffres = preg_replace('/\D/', '', $term);
        if (preg_match('/^[\d\s+().-]+$/', $term) && strlen($chiffres) >= 6) {
            $like = '%' . $chiffres . '%';
            $q->where(function ($w) use ($like, $chiffres) {
                $w->whereHas('client', fn ($c) => $c->withTrashed()
                    ->whereRaw("replace(replace(replace(coalesce(telephone,''), ' ', ''), '-', ''), '.', '') like ?", [$like]))
                  ->orWhere('reservations.reference', 'like', $like)
                  ->orWhere('reservations.id', (int) $chiffres);
            });
            return;
        }

        $mots = array_slice(preg_split('/\s+/', $term, -1, PREG_SPLIT_NO_EMPTY), 0, 5);
        foreach ($mots as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $q->where(function ($w) use ($mot, $like) {
                $w->where('reservations.reference', 'like', $like)
                  ->orWhere('reservations.ville_depart', 'like', $like)
                  ->orWhere('reservations.ville_arrivee', 'like', $like)
                  ->orWhere('reservations.compagnie', 'like', $like)
                  ->orWhereHas('client', fn ($c) => $c->withTrashed()->where(fn ($cc) => $cc
                      ->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)
                      ->orWhere('telephone', 'like', $like)->orWhere('email', 'like', $like)))
                  ->orWhereHas('participants', fn ($p) => $p->where(fn ($pp) => $pp
                      ->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)->orWhere('passeport_index', Coffre::empreinte($mot))))
                  ->orWhereHas('flightDetails', fn ($f) => $f->where(fn ($ff) => $ff
                      ->where('pnr', 'like', $like)->orWhere('ville_depart', 'like', $like)
                      ->orWhere('ville_arrivee', 'like', $like)->orWhere('compagnie', 'like', $like)))
                  ->orWhereHas('hotelDetails', fn ($h) => $h->where(fn ($hh) => $hh
                      ->where('etablissement', 'like', $like)->orWhere('ville', 'like', $like)->orWhere('numero_confirmation', 'like', $like)))
                  ->orWhereHas('carDetails', fn ($v) => $v->where(fn ($vv) => $vv
                      ->where('vehicule', 'like', $like)->orWhere('lieu_prise', 'like', $like)->orWhere('numero_confirmation', 'like', $like)))
                  ->orWhereHas('evisaDetails', fn ($e) => $e->where('pays_destination', 'like', $like))
                  ->orWhereHas('assuranceDetails', fn ($a) => $a->where('libelle', 'like', $like));
                if (ctype_digit($mot)) {
                    $w->orWhere('reservations.id', (int) $mot);
                }
            });
        }
    }

    /** Départs à venir d'abord (le plus proche en tête), puis les passés (récent d'abord), puis sans date. */
    public static function trierParDepart(Builder $q): Builder
    {
        $today = now()->toDateString();
        return $q->orderByRaw('case when depart_le is null then 2 when date(depart_le) >= ? then 0 else 1 end', [$today])
            ->orderByRaw('case when date(depart_le) >= ? then depart_le end asc', [$today])
            ->orderByRaw('depart_le desc')
            ->orderByDesc('reservations.created_at');
    }
}
