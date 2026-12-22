<?php

namespace App\Services;

use App\Models\DepartPrestation as P;
use App\Models\Dossier;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\VoyageDepart;
use App\Support\ClientFilters;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Carnet de voyage remis au client (programme avec ses vraies dates, prestations réservées,
 * rendez-vous, contacts, informations pratiques) et contenu des bons d'échange.
 *
 * Rien n'est enregistré : tout est refait à chaque ouverture, donc toujours à jour. Seul ce qui
 * est réservé y figure. Jamais de prix, de coût, de passeport, de note interne, ni le nom d'un
 * fournisseur que l'agence n'a pas elle-même choisi de montrer sur un bon d'échange.
 */
class Carnet
{
    /** Organisation interne de l'agence : pas dans un document remis au client. */
    private const INTERNES = ['Logistique'];

    /** Prestations du départ qui concernent cette inscription : celles du groupe et les siennes. */
    public static function prestations(Inscription $i): Collection
    {
        return collect(P::where('depart_id', $i->depart_id)
            ->where(fn ($w) => $w->whereNull('inscription_id')->orWhere('inscription_id', $i->id))
            ->whereNotIn('categorie', self::INTERNES)->orderBy('id')->get()->all());
    }

    /** Ce que le carnet montre déjà, et ce qui n'y est pas encore faute d'être réservé. */
    public static function etat(Inscription $i): array
    {
        [$ok, $non] = self::prestations($i)->partition(fn (P $p) => $p->statut === P::RESERVEE);

        return ['reservees' => $ok->count(), 'a_reserver' => $non->pluck('libelle')->values()->all()];
    }

    public static function pourInscription(Inscription $i): array
    {
        $i->loadMissing(['client', 'depart.voyage', 'lignes', 'voyageurs']);
        if ($i->statut !== Inscription::INSCRIT || ! $i->depart || $i->depart->statut === VoyageDepart::ANNULE) {
            self::refus('Le carnet de voyage se fait pour une inscription confirmée, sur un départ maintenu.');
        }
        $etape = self::etape($i);

        return self::document($i->reference, $etape['titre'], $i->client, [$etape], self::servicesDe($i), self::noms($i->client, VoyageursDepart::de($i)));
    }

    /** Dossier d'un client : ses vols, hôtels, voitures et voyages confirmés dans un seul carnet. */
    public static function pourDossier(Dossier $d): array
    {
        $d->loadMissing(['client', 'reservations.flightDetails', 'reservations.hotelDetails', 'reservations.carDetails', 'reservations.assuranceDetails',
            'reservations.participants', 'inscriptions.depart.voyage', 'inscriptions.client', 'inscriptions.voyageurs', 'inscriptions.lignes']);
        $inscriptions = collect($d->inscriptions->all())
            ->filter(fn (Inscription $i) => $i->statut === Inscription::INSCRIT && $i->depart && $i->depart->statut !== VoyageDepart::ANNULE)
            ->sortBy(fn (Inscription $i) => $i->depart->date_depart->toDateString())->values();
        $reservations = collect($d->reservations->all())->where('statut', Reservation::STATUT_CONFIRME);

        $services = $reservations->map(fn (Reservation $r) => self::deReservation($r))->filter()
            ->concat($inscriptions->flatMap(fn (Inscription $i) => self::servicesDe($i)));
        if ($services->isEmpty() && $inscriptions->isEmpty()) {
            self::refus("Ce dossier n'a encore rien de confirmé à mettre dans un carnet de voyage.");
        }
        $voyageurs = $inscriptions->flatMap(fn (Inscription $i) => VoyageursDepart::de($i))
            ->concat($reservations->flatMap(fn (Reservation $r) => self::passagers($r)));

        return self::document((string) $d->reference, $d->titre ?: 'Votre voyage', $d->client, $inscriptions->map(fn (Inscription $i) => self::etape($i))->all(),
            $services, self::noms($d->client, $voyageurs));
    }

    /** Bon d'échange d'un hôtel ou d'une voiture de la page Réservations. */
    public static function bonReservation(Reservation $r): array
    {
        if (! in_array($r->type, [Reservation::TYPE_HOTEL, Reservation::TYPE_VOITURE], true)) {
            self::refus("Le bon d'échange existe pour les hôtels et les voitures.");
        }
        if ($r->statut !== Reservation::STATUT_CONFIRME) {
            self::refus("Le bon d'échange se fait une fois la réservation confirmée.");
        }
        $r->loadMissing(['client', 'hotelDetails', 'carDetails', 'participants']);

        return [
            'numero' => $r->reference ?: "RES-{$r->id}", 'emis_le' => now(),
            // Le loueur n'est pas nommé : c'est un fournisseur de l'agence
            'prestataire' => $r->type === Reservation::TYPE_HOTEL ? $r->hotelDetails?->etablissement : null,
            'client' => self::nom($r->client), 'voyageurs' => self::noms($r->client, self::passagers($r)), 'personnes' => null,
            'service' => self::deReservation($r) ?? self::VIDE, 'remarques' => null,
        ];
    }

    /** Bon d'échange d'une prestation réservée, pour le groupe ou pour une seule inscription. */
    public static function bonPrestation(P $p): array
    {
        PrestationsDepart::exigerReservee($p);
        if ($i = $p->inscription) {
            $i->loadMissing(['client', 'lignes', 'voyageurs']);
            [$client, $voyageurs, $n] = [self::nom($i->client), self::noms($i->client, VoyageursDepart::de($i)), VoyageursDepart::attendus($i)];
        } else {
            $liste = VoyageursDepart::participants($p->depart);
            [$client, $voyageurs, $n] = [(string) $p->depart?->voyage?->nom, self::noms(null, $liste['voyageurs']), $liste['attendus']];
        }

        return [
            'numero' => $p->bon_numero, 'emis_le' => $p->bon_emis_le ?? now(), 'prestataire' => $p->bon_destinataire,
            'client' => $client, 'voyageurs' => $voyageurs, 'personnes' => $n, 'service' => self::service($p), 'remarques' => $p->remarques,
        ];
    }

    // ────────────────────────────────────────────────────────────────────────

    private const VIDE = ['categorie' => '', 'titre' => '', 'detail' => null, 'debut' => null, 'fin' => null, 'heure' => null, 'lieu' => null, 'numero' => null, 'prestataire' => null];

    private static function document(string $reference, string $titre, $client, array $etapes, Collection $services, array $voyageurs): array
    {
        $services = $services->sortBy(fn ($s) => ($s['debut'] ?? '9999-12-31') . ($s['heure'] ?? '99:99'))->values();
        $debuts = array_filter([...array_column($etapes, 'debut'), ...$services->pluck('debut')->all()]);
        $fins = array_filter([...$debuts, ...array_column($etapes, 'fin'), ...$services->pluck('fin')->all()]);

        return [
            'reference' => $reference, 'titre' => $titre, 'client' => self::nom($client), 'voyageurs' => $voyageurs,
            'debut' => $debuts ? min($debuts) : null, 'fin' => $fins ? max($fins) : null,
            'etapes' => $etapes, 'services' => $services->all(),
        ];
    }

    /** Un voyage du carnet : rendez-vous, programme daté, ce qui est inclus, infos pratiques. */
    private static function etape(Inscription $i): array
    {
        $d = $i->depart;
        $v = $d->voyage;
        $inclus = collect(preg_split('/\R/u', (string) $v?->inclus))->map(fn ($l) => trim((string) preg_replace('/^\s*[-*•–]\s*/u', '', $l)))->filter()->values()->all();

        return [
            'titre' => (string) $v?->nom, 'destination' => $v?->destination,
            'debut' => $d->date_depart?->toDateString(), 'fin' => $d->date_retour?->toDateString(),
            'rendez_vous' => $d->rendez_vous, 'contact' => $d->contact_sur_place,
            'jours' => collect((array) $v?->programme)->values()->map(fn ($j, $k) => [
                'date' => $d->date_depart?->copy()->addDays($k)->toDateString(), 'titre' => $j['titre'] ?? '', 'texte' => $j['texte'] ?? '',
                // Photos du jour, en vignettes (le PDF reste léger)
                'photos' => collect(\App\Support\PhotosProgramme::propres((int) $v->agency_id, $j['photos'] ?? []))
                    ->map(fn ($n) => \App\Support\PhotosProgramme::pourPdf((int) $v->agency_id, $n))->filter()->values()->all(),
            ])->all(),
            // Un programme écrit d'un bloc, pour les voyages sans jour par jour
            'texte' => blank($v?->programme) ? $v?->description : null,
            'inclus' => $inclus, 'infos' => $v?->infos_pratiques, 'conditions' => $v?->conditions,
        ];
    }

    private static function servicesDe(Inscription $i): Collection
    {
        return self::prestations($i)->where('statut', P::RESERVEE)->map(fn (P $p) => self::service($p))->values();
    }

    private static function service(P $p): array
    {
        return [
            'categorie' => $p->categorie, 'titre' => $p->libelle, 'detail' => $p->detail,
            'debut' => $p->date_debut?->toDateString(), 'fin' => $p->date_fin?->toDateString(), 'heure' => $p->heure, 'lieu' => $p->lieu,
            'numero' => $p->numero_confirmation, 'prestataire' => $p->bon_numero ? $p->bon_destinataire : null,
        ];
    }

    private static function deReservation(Reservation $r): ?array
    {
        $jour = fn ($d) => $d ? Carbon::parse($d)->toDateString() : null;
        $heure = fn ($d) => $d && Carbon::parse($d)->format('H:i') !== '00:00' ? Carbon::parse($d)->format('H:i') : null;
        $texte = fn (array $parts) => implode(', ', array_filter($parts)) ?: null;

        if ($r->type === Reservation::TYPE_BILLET_AVION && ($v = $r->flightDetails)) {
            $retour = $jour($v->date_arrivee);

            return [
                'categorie' => "Billet d'avion", 'titre' => implode(' - ', array_filter([$v->ville_depart, $v->ville_arrivee])) ?: "Billet d'avion",
                'detail' => $texte([$v->compagnie, $v->classe ? "classe {$v->classe}" : null]), 'debut' => $jour($v->date_depart), 'heure' => $heure($v->date_depart),
                'fin' => $retour && $retour > $jour($v->date_depart) ? $retour : null, 'numero' => $v->pnr,
            ] + self::VIDE;
        }
        if ($r->type === Reservation::TYPE_HOTEL && ($h = $r->hotelDetails)) {
            return [
                'categorie' => 'Hébergement', 'titre' => (string) $h->etablissement, 'lieu' => $h->ville, 'debut' => $jour($h->date_arrivee), 'fin' => $jour($h->date_depart),
                'detail' => $texte([$h->nb_chambres ? $h->nb_chambres . ($h->nb_chambres > 1 ? ' chambres' : ' chambre') : null, $h->type_chambre, $h->pension]),
                'numero' => $h->numero_confirmation,
            ] + self::VIDE;
        }
        if ($r->type === Reservation::TYPE_VOITURE && ($c = $r->carDetails)) {
            return [
                'categorie' => 'Voiture', 'titre' => (string) $c->vehicule, 'debut' => $jour($c->date_prise), 'heure' => $heure($c->date_prise), 'fin' => $jour($c->date_restitution),
                'lieu' => $texte([$c->lieu_prise ? "prise : {$c->lieu_prise}" : null, $c->lieu_restitution ? "retour : {$c->lieu_restitution}" : null]),
                'detail' => $texte([$c->nb_vehicules > 1 ? "{$c->nb_vehicules} véhicules" : null, $c->avec_chauffeur ? 'avec chauffeur' : 'sans chauffeur']),
                'numero' => $c->numero_confirmation,
            ] + self::VIDE;
        }
        if ($r->type === Reservation::TYPE_ASSURANCE && ($a = $r->assuranceDetails)) {
            return ['categorie' => 'Assurance', 'titre' => $a->libelle ?: 'Assurance voyage', 'debut' => $jour($a->date_debut), 'fin' => $jour($a->date_fin)] + self::VIDE;
        }

        return null;
    }

    private static function passagers(Reservation $r): Collection
    {
        return collect($r->participants->all())->map(fn ($p) => ['prenom' => $p->prenom, 'nom' => $p->nom]);
    }

    /** Noms sans doublon ; sans aucun voyageur saisi, le client. */
    private static function noms($client, Collection $voyageurs): array
    {
        $noms = $voyageurs->filter(fn ($v) => filled($v['nom'] ?? null) || filled($v['prenom'] ?? null))
            ->unique(fn ($v) => ClientFilters::cleNom($v['prenom'] ?? null, $v['nom'] ?? null))
            ->map(fn ($v) => trim(($v['prenom'] ?? '') . ' ' . ($v['nom'] ?? '')))->values()->all();

        return $noms ?: array_values(array_filter([self::nom($client)]));
    }

    private static function nom($client): string
    {
        return $client ? trim("{$client->prenom} {$client->nom}") : '';
    }

    private static function refus(string $message): never
    {
        throw ValidationException::withMessages(['document' => $message]);
    }
}
