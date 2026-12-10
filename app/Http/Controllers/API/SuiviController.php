<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\LienSuiviMail;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\DemandeVisa;
use App\Models\DocumentSuivi;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\LienSuivi;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Services\EncaissementService;
use App\Services\FactureDossier;
use App\Services\SuiviClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Côté agence : créer, envoyer et désactiver le lien de suivi d'une réservation,
 * d'une demande de visa ou d'un dossier client, remettre des documents au client,
 * vérifier ses justificatifs de paiement.
 */
class SuiviController extends Controller
{
    private const DISK = 'local';

    public function show(string $type, int $id)
    {
        return response()->json($this->presenter($this->dossier($type, $id)));
    }

    /** Crée le lien (ou rend l'actuel) ; `nouveau` remplace l'ancien, qui cesse de fonctionner. */
    public function lien(Request $request, string $type, int $id)
    {
        $d = $this->dossier($type, $id);
        $nouveau = $request->boolean('nouveau');

        DB::transaction(function () use ($d, $nouveau, $request) {
            $d->newQuery()->whereKey($d->id)->lockForUpdate()->first();
            $actif = LienSuivi::actifPour($d);
            if ($actif && ! $nouveau && $actif->utilisable()) {
                return;
            }
            LienSuivi::where(LienSuivi::cle($d))->whereNull('desactive_le')->update(['desactive_le' => now()]);
            LienSuivi::creerPour($d, $request->user()?->id);
            ActivityLog::record('suivi_lien', ($actif ? 'Nouveau lien' : 'Lien') . " de suivi créé ({$d->reference})", $d);
        });

        return response()->json($this->presenter($d), 201);
    }

    /** L'agent vient d'envoyer ou de copier le lien. */
    public function envoye(Request $request, string $type, int $id)
    {
        $canal = $request->validate(['canal' => 'required|in:whatsapp,copie'])['canal'];
        $d = $this->dossier($type, $id);
        $lien = LienSuivi::actifPour($d);
        abort_unless((bool) $lien, 422, "Aucun lien actif pour ce dossier.");
        $lien->update(['envoye_le' => now(), 'envoye_par_canal' => $canal]);

        return response()->json($this->presenter($d));
    }

    public function email(string $type, int $id)
    {
        $d = $this->dossier($type, $id);
        $lien = LienSuivi::actifPour($d);
        abort_unless($lien && $lien->utilisable(), 422, 'Aucun lien actif pour ce dossier.');
        $email = $d->client?->email;
        abort_unless((bool) $email, 422, "Ce client n'a pas d'adresse email.");

        try {
            Mail::to($email)->send(new LienSuiviMail(
                Agency::findOrFail($d->agency_id), SuiviClient::nom($d->client), (string) $d->reference,
                rtrim((string) config('app.frontend_url'), '/') . '/suivi/' . $lien->token(),
            ));
        } catch (\Throwable $e) {
            Log::warning('LienSuiviMail failed', ['lien' => $lien->id, 'error' => $e->getMessage()]);
            abort(502, "L'email n'a pas pu être envoyé. Essayez par WhatsApp.");
        }
        $lien->update(['envoye_le' => now(), 'envoye_par_canal' => 'email']);

        return response()->json($this->presenter($d));
    }

    public function desactiver(string $type, int $id)
    {
        $d = $this->dossier($type, $id);
        LienSuivi::where(LienSuivi::cle($d))->whereNull('desactive_le')->update(['desactive_le' => now()]);
        ActivityLog::record('suivi_desactive', "Lien de suivi désactivé ({$d->reference})", $d);

        return response()->json($this->presenter($d));
    }

    // ── Documents remis au client ───────────────────────────────────────────

    public function documentStore(Request $request, string $type, int $id)
    {
        $d = $this->dossier($type, $id);
        $data = $request->validate([
            'file'      => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
            'categorie' => ['required', Rule::in(DocumentSuivi::CATEGORIES_AGENCE)],
            'label'     => 'nullable|string|max:150',
        ], [
            'file.mimes' => 'Formats acceptés : PDF, JPG ou PNG.', 'file.mimetypes' => 'Formats acceptés : PDF, JPG ou PNG.',
            'file.max'   => 'Le fichier dépasse 10 Mo.',
        ]);
        $file = $request->file('file');

        DocumentSuivi::create(LienSuivi::cle($d) + [
            'agency_id'     => $d->agency_id,
            'origine'       => DocumentSuivi::ORIGINE_AGENCE,
            'categorie'     => $data['categorie'],
            'label'         => $data['label'] ?? null,
            'path'          => $file->store("suivi/agency_{$d->agency_id}/{$type}_{$d->id}", self::DISK),
            'disk'          => self::DISK,
            'original_name' => mb_substr($file->getClientOriginalName(), -150),
            'mime_type'     => $file->getMimeType(),
            'size'          => $file->getSize(),
            'uploaded_by'   => $request->user()?->id,
        ]);

        return response()->json($this->presenter($d), 201);
    }

    public function documentDestroy(DocumentSuivi $document)
    {
        // Un justificatif du client est une preuve : il se valide ou se refuse
        abort_if($document->origine === DocumentSuivi::ORIGINE_CLIENT, 422, 'Un justificatif envoyé par le client ne se supprime pas.');
        Storage::disk($document->disk)->delete($document->path);
        $document->delete();

        return response()->noContent();
    }

    public function download(DocumentSuivi $document)
    {
        abort_unless(Storage::disk($document->disk)->exists($document->path), 404, 'Fichier introuvable.');

        return Storage::disk($document->disk)->download($document->path, $document->original_name ?: basename($document->path), ['X-Content-Type-Options' => 'nosniff']);
    }

    // ── Justificatifs de paiement ───────────────────────────────────────────

    /** L'agent a vérifié la réception de l'argent : le paiement est enregistré. */
    public function valider(Request $request, DocumentSuivi $document)
    {
        $data = $request->validate([
            'montant'       => 'required|numeric|min:0.01',
            // Pas d'avoir : le client a envoyé de l'argent
            'mode_paiement' => ['required', Rule::in(array_diff(Paiement::MODES, [Paiement::MODE_AVOIR]))],
            'reference'     => 'nullable|string|max:100',
            'date_paiement' => ['nullable', 'date', 'before_or_equal:' . now()->addDay()->toDateString()],
            // Dossier sans facture unique : la facture que ce paiement règle
            'facture_id'    => 'nullable|integer',
        ]);

        $d = DB::transaction(function () use ($data, $document, $request) {
            $doc = $this->aVerifier($document);
            $d = $doc->dossier();
            abort_if(! $d || SuiviClient::estAnnule($d), 422, 'Ce dossier est annulé : le paiement ne peut pas être enregistré.');

            $facture = $this->factureAEncaisser($d, isset($data['facture_id']) ? (int) $data['facture_id'] : null);
            unset($data['facture_id']);
            $paiement = EncaissementService::encaisser($facture, ['notes' => 'Justificatif transmis par le client (lien de suivi)', 'statut' => 'recu'] + $data, $request->user()?->id);
            $doc->update(['statut' => DocumentSuivi::VALIDE, 'paiement_id' => $paiement->id, 'motif' => null,
                'traite_par' => $request->user()?->id, 'traite_le' => now()]);

            return $d;
        });

        return response()->json($this->presenter($d));
    }

    public function refuser(Request $request, DocumentSuivi $document)
    {
        $motif = $request->validate(['motif' => 'required|string|max:300'])['motif'];
        $d = DB::transaction(function () use ($document, $motif, $request) {
            $doc = $this->aVerifier($document);
            $doc->update(['statut' => DocumentSuivi::REFUSE, 'motif' => $motif, 'traite_par' => $request->user()?->id, 'traite_le' => now()]);

            return $doc->dossier();
        });

        return response()->json($d ? $this->presenter($d) : null);
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    /** Verrouille le justificatif : deux agents ne peuvent pas l'encaisser deux fois. */
    private function aVerifier(DocumentSuivi $document): DocumentSuivi
    {
        $doc = DocumentSuivi::whereKey($document->id)->lockForUpdate()->firstOrFail();
        abort_unless(
            $doc->origine === DocumentSuivi::ORIGINE_CLIENT && $doc->statut === DocumentSuivi::EN_VERIFICATION,
            422, 'Ce justificatif a déjà été traité.'
        );

        return $doc;
    }

    /**
     * La facture sur laquelle enregistrer l'argent reçu : la facture du dossier s'il y en
     * a une ; sinon celle de l'achat ; pour un dossier sans facture unique, la facture
     * choisie par l'agent (ou la seule qui reste à régler).
     */
    private function factureAEncaisser(Reservation|DemandeVisa|Dossier $d, ?int $factureId): Facture
    {
        if ($g = SuiviClient::groupe($d)) {
            return $g;
        }
        if ($d instanceof DemandeVisa) {
            return app(DemandeVisaController::class)->ensureFacture($d);
        }
        if ($d instanceof Reservation) {
            return app(ReservationController::class)->ensureFactureEmise($d);
        }
        $dues = $this->facturesARegler($d);
        if ($factureId) {
            $f = $dues->firstWhere('id', $factureId);
            abort_unless((bool) $f, 422, "Cette facture n'est pas à régler dans ce dossier.");

            return $f;
        }
        abort_if($dues->isEmpty(), 422, 'Aucune facture de ce dossier ne reste à régler.');
        abort_if($dues->count() > 1, 422, 'Choisissez la facture que ce paiement règle.');

        return $dues->first();
    }

    /** Factures du dossier qui attendent encore de l'argent, la plus ancienne d'abord. */
    private function facturesARegler(Dossier $d)
    {
        return SuiviClient::factures($d)->orderBy('date_facture')->orderBy('id')->get()
            ->filter(fn (Facture $f) => (float) $f->montant_total - FactureDossier::paye($f) > 0.5)->values();
    }

    /** Le scope multi-agences rend introuvable un dossier d'une autre agence. */
    private function dossier(string $type, int $id): Reservation|DemandeVisa|Dossier
    {
        return match ($type) {
            'visa'    => DemandeVisa::with('client')->findOrFail($id),
            'dossier' => Dossier::with('client')->findOrFail($id),
            default   => Reservation::with('client')->findOrFail($id),
        };
    }

    private function presenter(Reservation|DemandeVisa|Dossier $d): array
    {
        $lien = LienSuivi::actifPour($d);
        $docs = DocumentSuivi::where(LienSuivi::cle($d))->latest('id')->get();
        $groupe = SuiviClient::groupe($d);

        return [
            'reference' => $d->reference,
            'annule'    => SuiviClient::estAnnule($d),
            'client'    => $d->client ? $d->client->only(['id', 'nom', 'prenom', 'telephone', 'email']) : null,
            'reglement' => SuiviClient::reglement($d),
            // Où ira l'argent d'un justificatif validé
            'facture_dossier' => $groupe ? ['id' => $groupe->id, 'numero' => $groupe->numero] : null,
            'factures_a_regler' => $d instanceof Dossier && ! $groupe
                ? $this->facturesARegler($d)->map(fn (Facture $f) => [
                    'id' => $f->id, 'numero' => $f->numero,
                    'reste' => round((float) $f->montant_total - FactureDossier::paye($f), 2),
                ])->all()
                : null,
            'lien'      => $lien ? [
                'token'              => $lien->token(),
                'utilisable'         => $lien->utilisable(),
                'expire_le'          => $lien->expireLe()->toDateString(),
                'envoye_le'          => $lien->envoye_le,
                'envoye_par_canal'   => $lien->envoye_par_canal,
                'premiere_ouverture' => $lien->premiere_ouverture,
                'derniere_ouverture' => $lien->derniere_ouverture,
                'ouvertures'         => $lien->ouvertures,
            ] : null,
            'documents'     => $docs->where('origine', DocumentSuivi::ORIGINE_AGENCE)->values(),
            'justificatifs' => $docs->where('origine', DocumentSuivi::ORIGINE_CLIENT)->values(),
        ];
    }
}
