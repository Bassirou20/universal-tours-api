<?php

namespace App\Support;

use App\Http\Controllers\API\AvoirController;
use App\Http\Controllers\API\CotationController;
use App\Http\Controllers\API\FactureController;
use App\Http\Controllers\API\PaiementController;
use App\Http\Controllers\API\ProductionController;
use App\Http\Controllers\API\ReservationController;
use App\Models\ClientAvoir;
use App\Models\Cotation;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Model;

/**
 * Les documents que l'agence envoie à son client (facture, reçu, devis, proposition, carnet, bon) :
 * le même PDF que le bouton « PDF » de l'appli, joint à un e-mail ou partagé sur WhatsApp.
 *
 * WhatsApp ne reçoit pas de fichier d'un site : le message porte un lien vers le PDF. Ce lien
 * ne s'ouvre qu'avec sa signature (clé de l'application) et seulement {@see JOURS} jours.
 */
class PiecesClient
{
    public const TYPES = ['facture', 'recu', 'avoir', 'devis', 'cotation', 'carnet', 'carnet_dossier', 'bon_reservation'];

    public const JOURS = 30;

    /** Une lettre par sorte de document, pour un lien court. */
    private const CODES = ['facture' => 'f', 'recu' => 'r', 'avoir' => 'a', 'devis' => 'd', 'cotation' => 'c', 'carnet' => 'k', 'carnet_dossier' => 'm', 'bon_reservation' => 'b'];

    private const MODELES = [
        'facture' => Facture::class, 'recu' => Paiement::class, 'avoir' => ClientAvoir::class, 'devis' => Reservation::class,
        'cotation' => Cotation::class, 'carnet' => Inscription::class, 'carnet_dossier' => Dossier::class, 'bon_reservation' => Reservation::class,
    ];

    /** Le document de l'agence en cours, s'il peut partir chez le client (sinon 404 ou 422 avec la raison). */
    public static function verifier(string $type, int $id): Model
    {
        $m = (self::MODELES[$type])::findOrFail($id);
        match ($type) {
            'facture' => abort_if($m->statut === 'annule', 422, "La facture {$m->numero} est annulée : elle ne s'envoie plus."),
            'recu' => abort_unless($m->statut === 'recu', 422, "Ce paiement n'est pas reçu (annulé ?) : il n'a pas de reçu à envoyer."),
            'avoir' => abort_if($m->annule_le !== null, 422, "Ce mouvement d'avoir est annulé : il n'a pas de reçu à envoyer."),
            default => null,
        };

        return $m;
    }

    /**
     * Le PDF tel que le client le télécharge.
     *
     * @return array{nom: string, contenu: string}
     */
    public static function pdf(string $type, int $id): array
    {
        $m = self::verifier($type, $id);
        [$nom, $reponse] = match ($type) {
            'facture' => ["facture-{$m->numero}.pdf", app(FactureController::class)->pdfClient($m)],
            'recu' => ["recu-paiement-{$m->id}.pdf", app(PaiementController::class)->recu($m)],
            'avoir' => ["recu-{$m->reference}.pdf", app(AvoirController::class)->recu($m)],
            'devis' => ['devis-' . ($m->reference ?: $m->id) . '.pdf', app(ReservationController::class)->devisPdf($m)],
            'cotation' => ['proposition-' . ($m->reference ?: $m->id) . '.pdf', app(CotationController::class)->pdf($m)],
            'carnet' => ["carnet-de-voyage-{$m->reference}.pdf", app(ProductionController::class)->carnet($m)],
            'carnet_dossier' => ["carnet-de-voyage-{$m->reference}.pdf", app(ProductionController::class)->carnetDossier($m)],
            'bon_reservation' => ['bon-' . ($m->reference ?: $m->id) . '.pdf', app(ProductionController::class)->bonReservation($m)],
        };

        return ['nom' => preg_replace('/[^A-Za-z0-9._-]+/', '-', $nom), 'contenu' => (string) $reponse->getContent()];
    }

    /** Lien public du document, valable {@see JOURS} jours. */
    public static function lien(string $type, int $id): string
    {
        $fin = now()->addDays(self::JOURS)->timestamp;
        $code = self::CODES[$type];

        return url('/api/d/' . $code . $id . '-' . base_convert((string) $fin, 10, 36) . '-' . self::signature($code, $id, $fin));
    }

    /**
     * Le document désigné par un lien, et son agence ; null si le lien est faux.
     * « expire » dit qu'il était bon mais a passé sa date.
     *
     * @return array{type: string, id: int, agency_id: ?int, expire: bool}|null
     */
    public static function lire(string $jeton): ?array
    {
        if (! preg_match('/^([a-z])(\d{1,10})-([0-9a-z]{1,8})-([0-9a-f]{24})$/', $jeton, $m)) {
            return null;
        }
        [, $code, $id, $fin36, $sig] = $m;
        $type = array_search($code, self::CODES, true);
        $fin = (int) base_convert($fin36, 36, 10);
        if ($type === false || ! hash_equals(self::signature($code, (int) $id, $fin), $sig)) {
            return null;
        }
        $agence = (self::MODELES[$type])::withoutGlobalScopes()->whereKey((int) $id)->value('agency_id');

        return ['type' => $type, 'id' => (int) $id, 'agency_id' => $agence ? (int) $agence : null, 'expire' => $fin < now()->timestamp];
    }

    private static function signature(string $code, int $id, int $fin): string
    {
        return substr(hash_hmac('sha256', "piece|{$code}|{$id}|{$fin}", (string) config('app.key')), 0, 24);
    }
}
