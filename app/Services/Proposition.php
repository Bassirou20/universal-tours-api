<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Cotation;
use App\Models\CotationLien;
use App\Models\CotationReponse;

/**
 * Ce que le CLIENT voit d'une cotation, en PDF ou sur sa page : le service, son programme
 * et son prix total. Les prestations, les coûts, les fournisseurs, le gain, le prix par
 * personne et les notes ne sortent jamais d'ici.
 */
class Proposition
{
    private static function pluriel(int $n, string $un, string $plusieurs): string
    {
        return $n . ' ' . ($n > 1 ? $plusieurs : $un);
    }

    /**
     * « 6 adultes dont 1 en chambre individuelle, 2 enfants » ; les gratuités comptent comme
     * des adultes (le client ne voit pas qui voyage sans payer).
     */
    public static function voyageurs(array $calcul): string
    {
        $a = (int) $calcul['pax_payants'] + (int) $calcul['gratuites'];
        $e = (int) $calcul['enfants'];
        $i = (int) $calcul['individuelles'];

        return $e === 0 && $i === 0
            ? self::pluriel((int) $calcul['voyageurs'], 'voyageur', 'voyageurs')
            : self::pluriel($a, 'adulte', 'adultes') . ($i > 0 ? ' dont ' . $i . ' en chambre individuelle' : '') . ($e > 0 ? ', ' . self::pluriel($e, 'enfant', 'enfants') : '');
    }

    /** « 5 jours, 4 nuits », ou null sans les deux dates. */
    public static function duree(Cotation $c): ?string
    {
        if (! $c->date_debut || ! $c->date_fin || $c->date_fin->lt($c->date_debut)) {
            return null;
        }
        $nuits = (int) $c->date_debut->diffInDays($c->date_fin);

        return self::pluriel($nuits + 1, 'jour', 'jours') . ', ' . self::pluriel($nuits, 'nuit', 'nuits');
    }

    /** Une ligne saisie = un point de la liste (les puces tapées à la main sont retirées). */
    public static function inclus(Cotation $c): array
    {
        return collect(preg_split('/\R/u', (string) $c->inclus))
            ->map(fn ($l) => trim(preg_replace('/^\s*[-*•–]\s*/u', '', $l)))->filter()->values()->all();
    }

    /** Les prix proposés : un seul, ou un par formule. Le nom est vide quand il n'y a qu'un prix. */
    public static function prix(array $calcul): array
    {
        $une = fn (array $f, ?string $nom) => [
            'cle' => $f['cle'] ?? null, 'nom' => $nom, 'total' => round((float) $f['prix_total'], 2),
            'total_eur' => (float) $f['prix_total_eur'] > 0 ? round((float) $f['prix_total_eur'], 2) : null,
        ];
        $formules = $calcul['formules'] ?? [];

        return count($formules) > 1
            ? array_values(array_map(fn ($f, $k) => $une($f, trim((string) ($f['nom'] ?? '')) ?: 'Formule ' . ($k + 1)), $formules, array_keys($formules)))
            : [$une(['cle' => null] + $calcul, null)];
    }

    /** Le client peut-il donner son accord ? Sinon, pourquoi. */
    public static function etat(Cotation $c): string
    {
        return match (true) {
            $c->inscription_id || $c->reservation_id || $c->statut === 'acceptee' => 'acceptee',
            $c->statut === 'brouillon' => 'brouillon',
            $c->statut === 'refusee' => 'close',
            $c->statut === 'expiree' || ($c->valide_jusqu_au && $c->valide_jusqu_au->lt(today())) => 'expiree',
            default => 'ouverte',
        };
    }

    /** La page du client. */
    public static function page(CotationLien $lien): array
    {
        $c = $lien->cotation->loadMissing(['lignes', 'client']);
        $calcul = $c->calcul();
        $accord = $c->reponses()->where('type', CotationReponse::ACCORD)->latest('id')->first();
        $etat = self::etat($c);

        return [
            'agence'    => collect(SuiviClient::agence(Agency::find($c->agency_id)))->except('moyens')->all(),
            'reference' => $c->reference, 'titre' => $c->titre, 'destination' => $c->destination,
            'client'    => SuiviClient::nom($c->client) ?: null,
            'date_debut' => $c->date_debut?->toDateString(), 'date_fin' => $c->date_fin?->toDateString(),
            'duree'     => self::duree($c), 'voyageurs' => self::voyageurs($calcul),
            'photo'     => (bool) $c->photoFilePath(),
            'programme' => collect((array) $c->programme)->values()->map(fn ($j) => [
                'titre' => trim((string) ($j['titre'] ?? '')), 'texte' => trim((string) ($j['texte'] ?? '')),
                'photos' => \App\Support\PhotosProgramme::propres((int) $c->agency_id, $j['photos'] ?? []),
            ])->all(),
            'inclus'    => self::inclus($c), 'conditions' => trim((string) $c->conditions) ?: null,
            'prix'      => self::prix($calcul),
            'valide_jusqu_au' => $c->valide_jusqu_au?->toDateString(),
            'etat'      => $etat,
            // L'accord donné ici ; une cotation acceptée autrement n'en a pas
            'accord'    => $etat === 'acceptee' && $accord ? [
                'nom' => $accord->nom, 'le' => $accord->created_at->toIso8601String(), 'formule' => $accord->formule_nom, 'montant' => $accord->montant,
            ] : null,
            'questions' => $c->reponses()->where('type', CotationReponse::QUESTION)->latest('id')->limit(10)->get()
                ->map(fn (CotationReponse $q) => ['message' => $q->message, 'le' => $q->created_at->toIso8601String()])->all(),
            'peut_repondre' => SuiviClient::depotOuvert($c->agency_id),
        ];
    }
}
