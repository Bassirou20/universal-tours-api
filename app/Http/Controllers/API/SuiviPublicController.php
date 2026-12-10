<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\DemandeVisa;
use App\Models\DocumentSuivi;
use App\Models\Dossier;
use App\Models\EvisaDocument;
use App\Models\Facture;
use App\Models\LienSuivi;
use App\Models\Notification;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Services\NotificationService;
use App\Services\SuiviClient;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Page de suivi ouverte par le client (sans compte). Le middleware `lien.suivi`
 * a déjà vérifié le lien et fixé l'agence ; ici, tout identifiant reçu est
 * recherché DANS le dossier du lien.
 */
class SuiviPublicController extends Controller
{
    private const DISK = 'local';
    /** Envois du client en attente de traitement, par dossier (anti-abus). */
    private const MAX_EN_ATTENTE = 30;
    private const REGLE_FICHIER = ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'];
    private const MESSAGES = [
        'file.required'  => 'Choisissez un fichier.',
        'file.uploaded'  => "Le fichier n'a pas pu être envoyé. Il dépasse peut-être 10 Mo.",
        'file.mimes'     => 'Formats acceptés : photo (JPG, PNG) ou PDF.',
        'file.mimetypes' => 'Formats acceptés : photo (JPG, PNG) ou PDF.',
        'file.max'       => 'Le fichier dépasse 10 Mo.',
    ];

    public function show(Request $request)
    {
        $lien = $this->lien($request);

        // Aperçu depuis l'application de l'agence : ne compte pas comme une ouverture
        if (! $request->boolean('apercu')) {
            $nouveauJour = ! $lien->derniere_ouverture || ! $lien->derniere_ouverture->isToday();
            $lien->forceFill([
                'premiere_ouverture' => $lien->premiere_ouverture ?? now(),
                'derniere_ouverture' => now(),
                'ouvertures'         => $lien->ouvertures + 1,
            ])->save();
            if ($nouveauJour) {
                $d = $lien->dossier();
                ActivityLog::record('suivi_ouvert', "Suivi {$d->reference} ouvert par le client", $d);
            }
        }

        return response()->json(SuiviClient::pour($lien));
    }

    public function facture(Request $request, string $token, int $id)
    {
        $facture = SuiviClient::factures($this->lien($request)->dossier())->findOrFail($id);

        return app(FactureController::class)->pdfClient($facture);
    }

    public function recu(Request $request, string $token, int $id)
    {
        $lien = $this->lien($request);
        $d = $lien->dossier();
        [$paiement, $facture] = SuiviClient::paiementPourRecu($d, $id);
        $agency = Agency::find($lien->agency_id);

        return Pdf::loadView('pdf.recu_paiement', [
            'paiement'  => $paiement, 'facture' => $facture, 'agency' => $agency, 'logoPath' => $agency?->logoFilePath(),
            'client'    => SuiviClient::nom($d->client), 'reference' => $d->reference, 'mode' => SuiviClient::mode((string) $paiement->mode_paiement),
            'reglement' => SuiviClient::reglement($d),
        ])->setPaper('a5')->stream("recu-{$paiement->id}.pdf", ['Attachment' => false]);
    }

    public function document(Request $request, string $token, int $id)
    {
        $doc = SuiviClient::documentsAgence($this->lien($request)->dossier())->findOrFail($id);
        abort_unless(Storage::disk($doc->disk)->exists($doc->path), 404, 'Fichier introuvable.');

        return Storage::disk($doc->disk)->download($doc->path, $doc->original_name ?: basename($doc->path));
    }

    /** Le client envoie la preuve d'un paiement : rien n'est encaissé, l'agence vérifie. */
    public function justificatif(Request $request)
    {
        $lien = $this->lien($request);
        $d = $lien->dossier();
        $this->exigerDepotOuvert($lien, $d);
        $data = $request->validate([
            'file'    => self::REGLE_FICHIER,
            'montant' => 'nullable|numeric|min:1|max:999999999',
        ], self::MESSAGES);

        abort_if(
            DocumentSuivi::where(LienSuivi::cle($d))->where('statut', DocumentSuivi::EN_VERIFICATION)->count() >= 5,
            422, 'Plusieurs justificatifs sont déjà en cours de vérification par votre agence.'
        );

        $file = $request->file('file');
        $doc = DocumentSuivi::create(LienSuivi::cle($d) + [
            'agency_id'     => $lien->agency_id,
            'lien_id'       => $lien->id,
            'origine'       => DocumentSuivi::ORIGINE_CLIENT,
            'categorie'     => DocumentSuivi::JUSTIFICATIF,
            'path'          => $file->store($this->dossierFichiers($lien), self::DISK),
            'disk'          => self::DISK,
            'original_name' => $this->nomFichier($file->getClientOriginalName()),
            'mime_type'     => $file->getMimeType(),
            'size'          => $file->getSize(),
            'visible_client' => false,
            'montant'       => $data['montant'] ?? null,
            'statut'        => DocumentSuivi::EN_VERIFICATION,
        ]);

        $client = SuiviClient::nom($d->client) ?: 'Le client';
        $montant = $doc->montant ? ' de ' . number_format($doc->montant, 0, ',', ' ') . ' XOF' : '';
        ActivityLog::record('suivi_justificatif', "Justificatif de paiement{$montant} reçu du client ({$d->reference})", $d);
        NotificationService::notifyAll(
            type: 'client_justificatif', title: "Justificatif de paiement, {$d->reference}",
            body: "{$client} a transmis un justificatif{$montant}, à vérifier.",
            url: $this->urlDossier($d), data: LienSuivi::cle($d) + ['document_id' => $doc->id], agencyId: $lien->agency_id,
        );

        return response()->json(SuiviClient::pour($lien), 201);
    }

    /** Le client envoie une pièce de visa manquante ou refusée (pour un dossier : d'une de ses demandes). */
    public function piece(Request $request)
    {
        $lien = $this->lien($request);
        $d = $lien->dossier();
        if ($d instanceof Dossier) {
            $visaId = (int) $request->validate(['demande_visa_id' => ['required', 'integer', Rule::in($d->visas()->pluck('id')->all())]])['demande_visa_id'];
            $d = DemandeVisa::findOrFail($visaId);
        }
        abort_unless($d instanceof DemandeVisa, 404);
        $this->exigerDepotOuvert($lien, $d);

        $data = $request->validate([
            'file'         => self::REGLE_FICHIER,
            'type'         => ['required', Rule::in(DemandeVisa::PIECES_REQUISES)],
            'demandeur_id' => ['required', 'integer', Rule::in($d->demandeurs()->pluck('id')->all())],
        ], self::MESSAGES);

        $etat = SuiviClient::pieces($d);
        abort_unless($etat['ouvert'], 422, 'Le dossier est déjà déposé : contactez votre agence pour ajouter une pièce.');
        $piece = collect($etat['demandeurs'])->firstWhere('id', (int) $data['demandeur_id']);
        $piece = collect($piece['pieces'])->firstWhere('type', $data['type']);
        abort_if($piece['etat'] === 'recue', 422, 'Cette pièce a déjà été reçue par votre agence.');
        abort_if(
            EvisaDocument::where('demande_visa_id', $d->id)->where('depose_par_client', true)->where('statut', EvisaDocument::STATUT_EN_ATTENTE)->count() >= self::MAX_EN_ATTENTE,
            422, 'Trop de pièces sont en attente de vérification. Contactez votre agence.'
        );

        $file = $request->file('file');
        EvisaDocument::create([
            'agency_id'         => $lien->agency_id,
            'demande_visa_id'   => $d->id,
            'demandeur_id'      => (int) $data['demandeur_id'],
            'client_id'         => $d->client_id,
            'type'              => $data['type'],
            'path'              => $file->store("visas/agency_{$lien->agency_id}/demande_{$d->id}", self::DISK),
            'disk'              => self::DISK,
            'original_name'     => $this->nomFichier($file->getClientOriginalName()),
            'mime_type'         => $file->getMimeType(),
            'size'              => $file->getSize(),
            'statut'            => EvisaDocument::STATUT_EN_ATTENTE,
            'depose_par_client' => true,
        ]);

        ActivityLog::record('suivi_piece', 'Pièce « ' . SuiviClient::PIECES_LIBELLES[$data['type']] . " » reçue du client ({$d->reference})", $d);
        $this->notifierPieces($lien, $d);

        return response()->json(SuiviClient::pour($lien->refresh()), 201);
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    private function lien(Request $request): LienSuivi
    {
        return $request->attributes->get('lien');
    }

    private function exigerDepotOuvert(LienSuivi $lien, Reservation|DemandeVisa|Dossier $d): void
    {
        abort_if(SuiviClient::estAnnule($d), 422, 'Ce dossier est annulé.');
        abort_unless(SuiviClient::depotOuvert($lien->agency_id), 422, "L'envoi est momentanément indisponible. Contactez votre agence.");
    }

    /** Une seule notification non lue par dossier, même si le client envoie six pièces d'affilée. */
    private function notifierPieces(LienSuivi $lien, DemandeVisa $d): void
    {
        $n = EvisaDocument::where('demande_visa_id', $d->id)->where('depose_par_client', true)->where('statut', EvisaDocument::STATUT_EN_ATTENTE)->count();
        Notification::where('type', 'client_piece')->whereNull('read_at')->whereNull('important_at')->where('url', $this->urlDossier($d))->delete();
        NotificationService::notifyAll(
            type: 'client_piece', title: "Pièces reçues, {$d->reference}",
            body: (SuiviClient::nom($d->client) ?: 'Le client') . ' : ' . $n . ' pièce' . ($n > 1 ? 's' : '') . ' à vérifier.',
            url: $this->urlDossier($d), data: ['demande_visa_id' => $d->id], agencyId: $lien->agency_id,
        );
    }

    private function urlDossier(Reservation|DemandeVisa|Dossier $d): string
    {
        return match (true) {
            $d instanceof DemandeVisa => '/visas/',
            $d instanceof Dossier     => '/dossiers/',
            default                   => '/reservations/',
        } . $d->id;
    }

    private function dossierFichiers(LienSuivi $lien): string
    {
        return "suivi/agency_{$lien->agency_id}/" . match (true) {
            (bool) $lien->reservation_id  => "reservation_{$lien->reservation_id}",
            (bool) $lien->demande_visa_id => "visa_{$lien->demande_visa_id}",
            default                       => "dossier_{$lien->dossier_id}",
        };
    }

    private function nomFichier(?string $nom): string
    {
        return mb_substr(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', (string) $nom) ?: 'fichier', -150);
    }
}
