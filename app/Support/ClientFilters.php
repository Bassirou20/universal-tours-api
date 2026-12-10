<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Recherche, tris et filtres de la liste des clients ; tout est calculé sur tous leurs dossiers. */
class ClientFilters
{
    public const FILTRES = ['doit', 'part_bientot', 'sans_tel', 'inactifs'];
    public const JOURS_DEPART = 30;
    public const MOIS_INACTIF = 12;

    /** Téléphone réduit à ses chiffres. */
    private const SQL_TEL = "replace(replace(replace(replace(replace(replace(coalesce(clients.telephone,''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''), '+', '')";

    /** Reste dû sur toutes ses factures : réservations, visas et voyages (voir FactureFilters). */
    public static function sqlReste(): string
    {
        $f = FactureFilters::class;

        return '(coalesce((select sum(' . $f::sqlResteDe('reservation_id', 'reservations.id') . ') from reservations where reservations.client_id = clients.id), 0)
            + coalesce((select sum(' . $f::sqlResteDe('demande_visa_id', 'demandes_visa.id') . ') from demandes_visa where demandes_visa.client_id = clients.id), 0)
            + coalesce((select sum(' . $f::sqlResteDe('inscription_id', 'inscriptions.id') . ') from inscriptions where inscriptions.client_id = clients.id), 0))';
    }

    /** Prochain départ à venir : réservation, voyage ou visa. Null s'il n'y en a pas. */
    public static function sqlDepart(): string
    {
        $d = ReservationFilters::SQL_DEPART;

        return "nullif(least(
            coalesce((select min(date({$d})) from reservations where reservations.client_id = clients.id
                and reservations.statut <> 'annulee' and reservations.deleted_at is null and date({$d}) >= curdate()), '9999-12-31'),
            coalesce((select min(vd.date_depart) from inscriptions i inner join voyage_departs vd on vd.id = i.depart_id where i.client_id = clients.id
                and i.statut = 'inscrit' and vd.statut <> 'annule' and vd.date_depart >= curdate()), '9999-12-31'),
            coalesce((select min(v.date_voyage) from demandes_visa v where v.client_id = clients.id
                and v.statut <> 'annule' and v.deleted_at is null and v.date_voyage >= curdate()), '9999-12-31')), '9999-12-31')";
    }

    /** Dernière activité : dernier dossier ouvert, sinon création de la fiche. */
    public static function sqlActivite(): string
    {
        return "greatest(coalesce(clients.created_at, '2000-01-01'),
            coalesce((select max(r.created_at) from reservations r where r.client_id = clients.id and r.deleted_at is null), '2000-01-01'),
            coalesce((select max(v.created_at) from demandes_visa v where v.client_id = clients.id and v.deleted_at is null), '2000-01-01'),
            coalesce((select max(i.created_at) from inscriptions i where i.client_id = clients.id), '2000-01-01'))";
    }

    public static function sqlDossiers(): string
    {
        return "((select count(*) from reservations r where r.client_id = clients.id and r.deleted_at is null)
            + (select count(*) from demandes_visa v where v.client_id = clients.id and v.deleted_at is null)
            + (select count(*) from inscriptions i where i.client_id = clients.id))";
    }

    /** Chaque mot doit se retrouver quelque part : « Awa Diop » comme « Diop Awa ». */
    public static function search(Builder $q, string $term): Builder
    {
        $term = trim($term);
        if ($term === '') {
            return $q;
        }
        $chiffres = preg_replace('/\D/', '', $term);
        if (preg_match('/^[\d\s+().-]+$/', $term) && strlen($chiffres) >= 3) {
            // Avec ou sans indicatif : les 9 derniers chiffres suffisent
            return $q->whereRaw(self::SQL_TEL . ' like ?', ['%' . substr($chiffres, -9) . '%']);
        }
        foreach (array_slice(preg_split('/\s+/', $term, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $q->where(fn ($w) => $w->where('clients.nom', 'like', $like)->orWhere('clients.prenom', 'like', $like)
                ->orWhere('clients.email', 'like', $like)->orWhere('clients.telephone', 'like', $like));
        }

        return $q;
    }

    public static function filtrer(Builder $q, ?string $filtre): Builder
    {
        return match ($filtre) {
            'doit'         => $q->whereRaw(self::sqlReste() . ' > 0.5'),
            'part_bientot' => $q->whereRaw(self::sqlDepart() . ' <= ?', [now()->addDays(self::JOURS_DEPART)->toDateString()]),
            'sans_tel'     => $q->where(fn ($w) => $w->whereNull('clients.telephone')->orWhere('clients.telephone', '')),
            'inactifs'     => $q->whereRaw(self::sqlActivite() . ' < ?', [now()->subMonthsNoOverflow(self::MOIS_INACTIF)->toDateTimeString()]),
            default        => $q,
        };
    }

    public static function trier(Builder $q, ?string $tri): Builder
    {
        return match ($tri) {
            'recent'   => $q->orderByDesc('clients.created_at')->orderByDesc('clients.id'),
            'du'       => $q->orderByRaw(self::sqlReste() . ' desc')->orderBy('clients.nom')->orderBy('clients.id'),
            'depart'   => $q->orderByRaw(self::sqlDepart() . ' is null')->orderByRaw(self::sqlDepart())->orderBy('clients.id'),
            'activite' => $q->orderByRaw(self::sqlActivite() . ' desc')->orderByDesc('clients.id'),
            default    => $q->orderBy('clients.nom')->orderBy('clients.prenom')->orderBy('clients.id'),
        };
    }

    /** Neuf derniers chiffres : même numéro avec ou sans indicatif, avec ou sans espaces. */
    public static function cleTelephone(?string $tel): ?string
    {
        $c = preg_replace('/\D/', '', (string) $tel);

        return strlen($c) >= 7 ? substr($c, -9) : null;
    }

    /** « Awa DIOP » et « Diop awa » donnent la même clé, accents compris. */
    public static function cleNom(?string $prenom, ?string $nom): ?string
    {
        $s = mb_strtolower(\Illuminate\Support\Str::ascii(trim($prenom . ' ' . $nom)));
        $mots = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
        sort($mots);

        return count($mots) >= 2 ? implode(' ', $mots) : null;
    }
}
