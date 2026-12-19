<?php

namespace App\Services;

use App\Models\Inscription;
use App\Models\VoyageDepart;
use App\Support\Passeport;
use Illuminate\Support\Collection;

/** Les personnes qui partent, une par une, et l'état de leurs papiers. */
class VoyageursDepart
{
    /** Voyageurs saisis, complétés par ce que la fiche du client sait déjà quand c'est lui. */
    public static function de(Inscription $i): Collection
    {
        return collect($i->voyageurs->all())->map(fn ($v) => ClientIdentite::proposer($i->client, $v->toArray()))->values();
    }

    /** Nombre de personnes attendues (un bébé sans place compte aussi). */
    public static function attendus(Inscription $i): int
    {
        return (int) $i->lignes->sum(fn ($l) => $l->quantite * max(1, $l->personnes));
    }

    /**
     * Par inscription du départ : ses voyageurs, les noms qui manquent, les passeports.
     * Le numéro de passeport n'est pas envoyé : l'écran n'a besoin que de son état.
     */
    public static function parInscription(VoyageDepart $d, Collection $inscriptions): array
    {
        $requis = (bool) $d->voyage?->passeport_requis;
        $jour = fn ($v) => $v ? substr((string) $v, 0, 10) : null;

        return collect($inscriptions->all())->where('statut', '!=', Inscription::ANNULEE)->map(function (Inscription $i) use ($d, $requis, $jour) {
            $voyageurs = self::de($i)->map(fn ($v) => [
                'id' => $v['id'], 'nom' => trim("{$v['prenom']} {$v['nom']}"),
                'date_naissance' => $jour($v['date_naissance']), 'nationalite' => $v['nationalite'], 'remarques' => $v['remarques'],
                'passeport' => $requis ? Passeport::etat($v['passeport_numero'], $v['passeport_expiration'], $d->date_depart, $d->date_retour) : null,
                'passeport_expiration' => $jour($v['passeport_expiration']),
            ]);

            return [
                'inscription_id' => $i->id, 'reference' => $i->reference, 'statut' => $i->statut,
                'client' => trim("{$i->client?->prenom} {$i->client?->nom}"),
                'attendus' => self::attendus($i), 'manquants' => max(0, self::attendus($i) - $voyageurs->count()),
                'voyageurs' => $voyageurs->all(),
            ];
        })->values()->all();
    }

    /** Participants confirmés, à plat, pour les documents. */
    public static function participants(VoyageDepart $d): array
    {
        $inscriptions = collect($d->inscriptions()->where('statut', Inscription::INSCRIT)->with(['client', 'lignes', 'voyageurs'])->orderBy('id')->get()->all());

        return [
            'voyageurs' => $inscriptions->flatMap(fn (Inscription $i) => self::de($i)->map(fn ($v) => $v + [
                'groupe' => trim("{$i->client?->prenom} {$i->client?->nom}"),
            ]))->values(),
            'attendus'  => (int) $inscriptions->sum(fn (Inscription $i) => self::attendus($i)),
        ];
    }
}
