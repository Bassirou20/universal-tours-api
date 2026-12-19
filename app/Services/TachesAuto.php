<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Cotation;
use App\Models\CotationReponse;
use App\Models\Inscription;
use App\Models\Tache;
use App\Models\User;
use App\Models\VoyageDepart;
use App\Support\TacheReglages;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Tâches créées au bon moment, selon les réglages de l'agence (TacheReglages) :
 *  - cotation en brouillon : la terminer et l'envoyer ; envoyée : relancer le client ;
 *    acceptée en ligne : créer l'inscription ; question du client : lui répondre ;
 *  - départ avec des inscrits : envoyer les carnets avant, prendre des nouvelles au retour.
 *
 * Chaque tâche a une clé : elle n'est jamais créée deux fois, et une tâche supprimée par
 * l'équipe ne revient pas. Quand elle n'a plus d'objet, elle disparaît toute seule (ou
 * passe « faite » si le travail vient d'être fait).
 */
class TachesAuto
{
    /** À chaque changement de statut, d'envoi ou de client d'une cotation. */
    public static function cotation(Cotation $c): void
    {
        if ($c->trashed()) {
            self::ouvertes('cotation', [$c->id])->each->forceDelete();

            return;
        }
        $regles = self::regles((int) $c->agency_id);
        $ouverte = ! $c->inscription_id && ! $c->reservation_id;
        $qui = self::client($c);
        $base = ['client_id' => $c->client_id, 'sujet_type' => 'cotation', 'sujet_id' => $c->id, 'assigne_a' => self::membre($c->created_by, (int) $c->agency_id)];

        self::tenir($c->agency_id, 'cotation_a_envoyer', "cotation_a_envoyer:{$c->id}", $ouverte && $c->statut === 'brouillon' && $c->client_id, $base + [
            'titre' => "Terminer et envoyer la proposition « {$c->titre} »" . ($qui ? " à {$qui}" : ''),
            'echeance' => self::apres($c->created_at, $regles['cotation_a_envoyer']['jours']),
        ], creer: $regles['cotation_a_envoyer']['actif'], faite: $c->statut === 'envoyee');

        self::tenir($c->agency_id, 'relance_cotation', "relance_cotation:{$c->id}", $ouverte && $c->statut === 'envoyee' && $c->envoyee_le, $base + [
            'titre' => 'Relancer ' . ($qui ?: 'le client') . " pour « {$c->titre} »",
            'echeance' => self::apres($c->envoyee_le, $regles['relance_cotation']['jours']),
        ], creer: $regles['relance_cotation']['actif'], reprendre: $c->wasChanged('envoyee_le'));

        $accord = $c->statut === 'acceptee' && $ouverte ? $c->reponses()->where('type', CotationReponse::ACCORD)->latest('id')->first() : null;
        self::tenir($c->agency_id, 'cotation_acceptee', "cotation_acceptee:{$c->id}", (bool) $accord, $base + [
            'titre' => "Créer l'inscription de " . ($qui ?: $accord?->nom) . " pour « {$c->titre} »",
            'echeance' => self::apres($accord?->created_at, $regles['cotation_acceptee']['jours']),
        ], creer: $regles['cotation_acceptee']['actif'], faite: (bool) $c->inscription_id);
    }

    public static function question(Cotation $c, CotationReponse $q): void
    {
        $r = self::regles((int) $c->agency_id)['cotation_question'];
        self::tenir($c->agency_id, 'cotation_question', "cotation_question:{$q->id}", true, [
            'titre' => "Répondre à {$q->nom} sur « {$c->titre} »", 'note' => $q->message,
            'client_id' => $c->client_id, 'sujet_type' => 'cotation', 'sujet_id' => $c->id,
            'assigne_a' => self::membre($c->created_by, (int) $c->agency_id),
            'echeance' => self::apres(now(), $r['jours']),
        ], creer: $r['actif']);
    }

    /** À chaque inscription, annulation ou changement de date d'un départ. */
    public static function depart(?VoyageDepart $d): void
    {
        if (! $d) {
            return;
        }
        $regles = self::regles((int) $d->agency_id);
        $inscrits = Inscription::query()->where('depart_id', $d->id)->where('statut', Inscription::INSCRIT);
        $n = (clone $inscrits)->count();
        $vit = ! $d->trashed() && $d->statut !== VoyageDepart::ANNULE && $n > 0;
        $seule = $n === 1 ? $inscrits->with('client')->first() : null;
        $qui = $seule ? trim(($seule->client?->prenom ?? '') . ' ' . ($seule->client?->nom ?? '')) : '';
        $nom = $d->voyage?->nom ?? 'le voyage';
        $retour = $d->date_retour ?? $d->date_depart;
        $base = ['client_id' => $seule?->client_id, 'sujet_type' => 'depart', 'sujet_id' => $d->id];

        self::tenir($d->agency_id, 'carnet_voyage', "carnet_voyage:{$d->id}", $vit && $d->date_depart?->gte(today()), $base + [
            'titre' => $qui !== '' ? "Envoyer le carnet de voyage à {$qui}, « {$nom} »" : "Envoyer les carnets de voyage, « {$nom} »",
            'echeance' => $d->date_depart?->copy()->subDays($regles['carnet_voyage']['jours'])->max(today())->toDateString(),
        ], creer: $regles['carnet_voyage']['actif'], suivreDate: $d->wasChanged('date_depart'));

        self::tenir($d->agency_id, 'retour_voyage', "retour_voyage:{$d->id}", $vit && $retour?->gte(today()), $base + [
            'titre' => 'Prendre des nouvelles ' . ($qui !== '' ? "de {$qui}" : 'des voyageurs') . " au retour de « {$nom} »",
            'echeance' => self::apres($retour, $regles['retour_voyage']['jours']),
        ], creer: $regles['retour_voyage']['actif'], suivreDate: $d->wasChanged(['date_depart', 'date_retour']));
    }

    /** Cotations expirées pendant la nuit (mises à jour en masse, donc sans événement). */
    public static function cotationsExpirees(array $ids): void
    {
        self::ouvertes('cotation', $ids)->where('auto_type', 'relance_cotation')->each->forceDelete();
    }

    // ────────────────────────────────────────────────────────────────────────

    /** Tâches automatiques encore à faire sur ces fiches. */
    private static function ouvertes(string $sujet, array $ids): \Illuminate\Support\Collection
    {
        return Tache::withoutGlobalScopes()->whereNull('deleted_at')->whereNull('fait_le')->whereNotNull('auto_type')
            ->where('sujet_type', $sujet)->whereIn('sujet_id', $ids)->get();
    }

    /**
     * Met une tâche automatique en accord avec la situation.
     *
     * @param  bool  $utile     la tâche a un objet aujourd'hui
     * @param  bool  $creer     l'agence veut cette sorte de tâche (sinon seules les existantes suivent)
     * @param  bool  $faite     sans objet parce que le travail vient d'être fait
     * @param  bool  $reprendre l'événement se répète (proposition renvoyée) : la tâche repart à zéro
     * @param  bool  $suivreDate la date du voyage vient de changer : l'échéance suit (sinon celle de l'équipe reste)
     */
    private static function tenir(int $agencyId, string $type, string $cle, bool $utile, array $champs, bool $creer, bool $faite = false, bool $reprendre = false, bool $suivreDate = false): void
    {
        $t = Tache::withoutGlobalScopes()->where('agency_id', $agencyId)->where('auto_cle', $cle)->first();

        if (! $utile) {
            if ($t && ! $t->fait_le && ! $t->trashed()) {
                $faite ? $t->forceFill(['fait_le' => now(), 'fait_par' => Auth::id()])->save() : $t->forceDelete();
            }

            return;
        }
        $champs['titre'] = mb_strimwidth($champs['titre'], 0, 190, '…');
        if (! $t) {
            if ($creer) {
                (new Tache)->forceFill($champs + ['agency_id' => $agencyId, 'auto_type' => $type, 'auto_cle' => $cle, 'created_by' => null])->save();
            }

            return;
        }
        if ($reprendre && $creer) {
            $t->forceFill(['fait_le' => null, 'fait_par' => null, 'deleted_at' => null] + $champs)->save();

            return;
        }
        // Le membre désigné, la note et l'échéance changée à la main restent ceux de l'équipe
        if (! $t->fait_le && ! $t->trashed()) {
            $t->forceFill(array_diff_key($champs, ['assigne_a' => 1, 'note' => 1] + ($suivreDate ? [] : ['echeance' => 1])))->save();
        }
    }

    private static function apres($date, int $jours): ?string
    {
        return $date ? Carbon::parse($date)->addDays($jours)->toDateString() : null;
    }

    private static function regles(int $agencyId): array
    {
        return TacheReglages::pour(Agency::find($agencyId));
    }

    private static function client(Cotation $c): string
    {
        $c->loadMissing('client');

        return trim(($c->client?->prenom ?? '') . ' ' . ($c->client?->nom ?? ''));
    }

    /** Le membre qui suit le dossier, s'il travaille encore dans l'agence ; sinon toute l'équipe. */
    private static function membre(?int $userId, int $agencyId): ?int
    {
        return $userId && User::whereKey($userId)->where('agency_id', $agencyId)->where('actif', true)->exists() ? $userId : null;
    }
}
