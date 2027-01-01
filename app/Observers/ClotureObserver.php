<?php

namespace App\Observers;

use App\Models\DemandeVisa;
use App\Models\Depense;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Services\Clotures;
use App\Services\CoutVente;
use Illuminate\Database\Eloquent\Model;

/**
 * Mois clôturé : refuse tout ce qui en changerait les comptes, quel que soit l'écran. Le nom d'un
 * passager, son PNR, une date de voyage ou une note se corrigent toujours : ils ne comptent pas.
 *
 * Ce qui commence à compter aujourd'hui compte aujourd'hui : une réservation en attente confirmée,
 * un chèque enfin encaissé ou une facture enfin émise prennent la date du jour quand leur mois
 * d'origine est clôturé.
 */
class ClotureObserver
{
    public function saving(Model $m): void
    {
        [$date, $champs, $quoi] = self::regle($m);
        if (! $date) {
            return;
        }
        $avant = $m->exists && self::compte($m, true) ? $m->getOriginal($date) : null;
        $apres = self::compte($m, false) ? ($m->{$date} ?? now()) : null;
        if ($m->exists && ! $avant && $apres && ! $m->isDirty($date) && Clotures::estClos($m->agency_id, $apres)) {
            if (self::attendait($m)) {
                $m->{$date} = $date === 'created_at' ? now() : now()->toDateString();

                return;
            }
        }
        if (! $m->exists || $m->isDirty($champs)) {
            foreach (array_filter([$avant, $apres]) as $jour) {
                if (Clotures::estClos($m->agency_id, $jour)) {
                    Clotures::refuser($jour, $quoi);
                }
            }
        }
        if ($m instanceof Depense) {
            self::venteReliee($m);
        }
    }

    public function deleting(Model $m): void
    {
        [$date, , , $suppression] = self::regle($m) + [3 => null];
        if (! $date) {
            return;
        }
        if (self::compte($m, true) && Clotures::estClos($m->agency_id, $m->getOriginal($date))) {
            Clotures::refuser($m->getOriginal($date), $suppression);
        }
        if ($m instanceof Depense) {
            self::venteReliee($m, true);
        }
    }

    /** Sortie de la corbeille : la vente reviendrait dans les comptes du mois. */
    public function restoring(Model $m): void
    {
        [$date] = self::regle($m);
        if ($date && self::compte($m, false) && Clotures::estClos($m->agency_id, $m->{$date})) {
            Clotures::refuser($m->{$date}, 'cette vente ne peut plus y revenir');
        }
    }

    /** @return array{0: ?string, 1: array<int, string>, 2: string, 3: string} date qui range l'élément, champs qui comptent, refus */
    private static function regle(Model $m): array
    {
        $vente = ['le prix et l\'état de cette vente ne changent plus', 'cette vente ne peut plus être supprimée'];

        return match (true) {
            $m instanceof Reservation => ['created_at', ['montant_total', 'montant_sous_total', 'montant_taxes', 'montant_tva', 'statut', 'type', 'client_id', 'created_at'], ...$vente],
            $m instanceof DemandeVisa => ['created_at', self::champsVisa($m), ...$vente],
            $m instanceof Inscription => ['created_at', ['montant_du', 'penalite', 'statut', 'client_id', 'created_at'], ...$vente],
            $m instanceof Paiement => ['date_paiement', ['montant', 'mode_paiement', 'date_paiement', 'statut', 'facture_id'],
                $m->exists ? 'ce paiement ne se modifie plus et ne s\'annule plus' : 'aucun paiement ne s\'y ajoute. Vérifiez la date du paiement', 'ce paiement ne peut plus être supprimé'],
            // Achat d'une vente et TVA : ces dépenses suivent la vente, déjà protégée
            $m instanceof Depense && ! $m->estAutomatique() => ['date_depense', ['montant', 'categorie', 'date_depense', 'reservation_id', 'demande_visa_id', 'depart_id'],
                $m->exists ? 'le montant, la catégorie et la date de cette dépense ne changent plus' : 'aucune dépense ne s\'y ajoute. Vérifiez la date de la dépense', 'cette dépense ne peut plus être supprimée'],
            $m instanceof Facture && ! $m->estGroupe() => ['date_facture', self::champsFacture($m),
                $m->exists ? 'cette facture ne se modifie plus et ne s\'annule plus' : 'aucune facture ne s\'y ajoute', 'cette facture ne peut plus être supprimée'],
            default => [null, [], '', ''],
        };
    }

    /** L'élément entre-t-il dans les comptes, avant (valeurs d'origine) ou après ce qui est en cours ? */
    private static function compte(Model $m, bool $avant): bool
    {
        $statut = $avant ? $m->getOriginal('statut') : $m->statut;

        return match (true) {
            $m instanceof Reservation => $statut === Reservation::STATUT_CONFIRME,
            $m instanceof DemandeVisa => $statut !== DemandeVisa::STATUT_ANNULE,
            $m instanceof Inscription => $statut === Inscription::INSCRIT || ($statut === Inscription::ANNULEE && (float) ($avant ? $m->getOriginal('penalite') : $m->penalite) > 0),
            $m instanceof Paiement => ($statut ?? 'recu') === 'recu' || ! $m->exists,
            $m instanceof Facture => ! in_array($statut, ['annule', 'brouillon'], true),
            default => true,
        };
    }

    /** En attente jusqu'ici : ni annulé, ni déjà compté. */
    private static function attendait(Model $m): bool
    {
        $statut = $m->getOriginal('statut');

        return match (true) {
            $m instanceof Reservation => $statut === Reservation::STATUT_EN_ATTENTE,
            $m instanceof Inscription => $statut === Inscription::ATTENTE,
            $m instanceof Paiement => $statut === 'en_attente',
            $m instanceof Facture => $statut === 'brouillon',
            default => false,
        };
    }

    /** L'avancement d'un visa (déposé, décidé, rendu) continue ; son annulation, elle, compte. */
    private static function champsVisa(DemandeVisa $v): array
    {
        $champs = ['montant_total', 'montant_tva', 'frais_consulaires', 'frais_service', 'client_id', 'created_at'];
        $annulation = $v->exists && ($v->getOriginal('statut') === DemandeVisa::STATUT_ANNULE) !== ($v->statut === DemandeVisa::STATUT_ANNULE);

        return $annulation ? [...$champs, 'statut'] : $champs;
    }

    /** L'état « payée » d'une facture suit ses paiements ; son annulation, elle, compte. */
    private static function champsFacture(Facture $f): array
    {
        $champs = ['montant_total', 'montant_taxes', 'montant_tva', 'nature', 'date_facture'];
        $annulation = $f->exists && ($f->getOriginal('statut') === 'annule') !== ($f->statut === 'annule');

        return $annulation ? [...$champs, 'statut'] : $champs;
    }

    /** Dépense reliée à une vente d'un mois clôturé : possible tant que le coût de cette vente reste le même. */
    private static function venteReliee(Depense $d, bool $supprimee = false): void
    {
        if ($d->estAutomatique() || (! $supprimee && $d->exists && ! $d->isDirty(['montant', 'categorie', 'reservation_id', 'demande_visa_id']))) {
            return;
        }
        foreach (['reservation_id' => Reservation::class, 'demande_visa_id' => DemandeVisa::class] as $colonne => $classe) {
            foreach (array_unique(array_filter([$d->getOriginal($colonne), $d->{$colonne}])) as $id) {
                $vente = $classe::find($id);
                if ($vente && self::compte($vente, true) && Clotures::estClos($vente->agency_id, $vente->created_at) && CoutVente::changeAvec($vente, $d, $supprimee)) {
                    Clotures::refuser($vente->created_at, "cette dépense changerait le coût de la vente {$vente->reference}, qui est de ce mois");
                }
            }
        }
    }
}
