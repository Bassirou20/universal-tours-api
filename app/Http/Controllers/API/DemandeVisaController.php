<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEvisaDocumentRequest;
use App\Http\Resources\EvisaDocumentResource;
use App\Models\Agency;
use App\Models\DemandeVisa;
use App\Models\DemandeVisaDemandeur;
use App\Models\EvisaDocument;
use App\Models\Facture;
use App\Models\Fournisseur;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Observers\PaiementObserver;
use App\Services\EncaissementService;
use App\Services\FacturationService;
use App\Support\Coffre;
use App\Support\FactureFilters;
use App\Support\FichiersPrives;
use App\Services\ClientIdentite;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Demandes de visa : dossier, demandeurs (identité, passeport, photo, décision),
 * pièces justificatives, facture et encaissements.
 */
class DemandeVisaController extends Controller
{
    private const DISK = 'local';

    /** Montant encaissé d'une demande (sous-requête : pas de jointure soumise au global scope). */
    private const SQL_PAYE = "(select coalesce(sum(p.montant), 0) from paiements p inner join factures f on f.id = p.facture_id
        where f.demande_visa_id = demandes_visa.id and p.statut = 'recu')";

    /**
     * GET /demandes-visa?search=&statut=&client_id=&impaye=1&tri=depart|recent&per_page=
     * Réponse paginée + `counts` (par étape, pour la recherche en cours) et
     * `impayes` (nombre et reste dû des dossiers non soldés).
     */
    public function index(Request $request)
    {
        $base = DemandeVisa::query()->creePar($request->integer('cree_par') ?: null);
        if ($request->filled('client_id')) {
            $base->where('client_id', (int) $request->get('client_id'));
        }
        if ($request->filled('search')) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->get('search'))) . '%';
            $base->where(fn ($w) => $w->where('reference', 'like', $like)
                ->orWhere('pays_destination', 'like', $like)
                ->orWhereHas('client', fn ($c) => $c->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)->orWhere('telephone', 'like', $like))
                ->orWhereHas('demandeurs', fn ($d) => $d->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)->orWhere('passeport_index', Coffre::empreinte($request->get('search')))));
        }

        // Compteurs des filtres (indépendants de l'étape choisie)
        $counts = (clone $base)->selectRaw('statut, count(*) as n')->groupBy('statut')->pluck('n', 'statut')
            ->map(fn ($n) => (int) $n)->all();
        $reste = FactureFilters::sqlResteDe('demande_visa_id', 'demandes_visa.id');
        $impayes = (clone $base)->whereRaw("{$reste} > 0.5")->selectRaw("count(*) as n, coalesce(sum({$reste}), 0) as reste")->toBase()->first();

        $q = (clone $base)
            ->select('demandes_visa.*')
            ->selectRaw(self::SQL_PAYE . ' as paye_calc')
            ->with(['client:id,nom,prenom,telephone', 'demandeurs:id,demande_visa_id,position,nom,prenom,decision,passeport_expiration,photo_path', DemandeVisa::AVEC_CREATEUR])
            ->withCount(['demandeurs', 'documents']);
        if ($request->filled('statut')) {
            $q->where('statut', $request->get('statut'));
        }
        if ($request->boolean('impaye')) {
            $q->whereRaw("{$reste} > 0.5");
        }
        $request->get('tri') === 'depart'
            // Départs à venir d'abord (du plus proche au plus lointain), puis les passés, puis sans date
            ? $q->orderByRaw('date_voyage is null')->orderByRaw('date_voyage < ?', [now()->toDateString()])
                ->orderBy('date_voyage')->orderByDesc('id')
            : $q->orderByDesc('id');

        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));
        $page = $q->paginate($perPage);

        // Avancement des pièces requises (passeport, photo, justificatif, formulaire) par demandeur
        $docs = EvisaDocument::whereIn('demande_visa_id', $page->getCollection()->pluck('id'))
            ->whereIn('type', DemandeVisa::PIECES_REQUISES)
            ->whereIn('statut', [EvisaDocument::STATUT_RECU, EvisaDocument::STATUT_VALIDE])
            ->get(['demande_visa_id', 'demandeur_id', 'type'])->groupBy('demande_visa_id');

        $page->getCollection()->each(function (DemandeVisa $d) use ($docs) {
            $paye = round((float) $d->paye_calc, 2);
            $d->setAttribute('paye', $paye);
            $d->setAttribute('reste', round(max(0, (float) $d->montant_total - $paye), 2));
            unset($d->paye_calc);

            $ids = $d->demandeurs->pluck('id')->map(fn ($i) => (int) $i)->all();
            $seul = count($ids) === 1 ? $ids[0] : null;
            $presentes = collect($docs->get($d->id, []))
                ->map(fn ($doc) => [$doc->demandeur_id ? (int) $doc->demandeur_id : $seul, $doc->type])
                ->filter(fn ($k) => $k[0] !== null && in_array($k[0], $ids, true))
                ->map(fn ($k) => $k[0] . ':' . $k[1])->unique()->count();
            $d->setAttribute('pieces_presentes', $presentes);
            $d->setAttribute('pieces_requises', count($ids) * count(DemandeVisa::PIECES_REQUISES));
        });

        return response()->json(array_merge($page->toArray(), [
            'counts'  => $counts,
            'impayes' => ['nombre' => (int) ($impayes->n ?? 0), 'reste' => round((float) ($impayes->reste ?? 0), 2)],
        ]));
    }

    /** GET /demandes-visa/{demande} */
    public function show(DemandeVisa $demande)
    {
        return response()->json($this->present($demande));
    }

    /** POST /demandes-visa */
    public function store(Request $request)
    {
        $data = $this->validated($request, true);

        $demande = DB::transaction(function () use ($data) {
            $demandeurs = $data['demandeurs'];
            unset($data['demandeurs']);
            $data = array_merge($data, Fournisseur::pourVente($data, Reservation::TYPE_EVISA));

            $demande = DemandeVisa::create($data + ['statut' => DemandeVisa::STATUT_CONSTITUTION]);
            $demande->refresh();
            $this->syncDemandeurs($demande, $demandeurs);
            $this->assignReference($demande);
            $this->refreshMontant($demande);
            $this->ensureFacture($demande);
            return $demande;
        });

        $demande->loadMissing(['client', 'demandeurs']);
        $nb = $demande->demandeurs->count();
        NotificationService::notifyAll(
            type:  'visa_created',
            title: 'Nouvelle demande de visa : ' . NotificationService::nom($demande->client),
            body:  NotificationService::phrases(
                implode(', ', array_filter([$demande->pays_destination, NotificationService::pluriel($nb, 'demandeur')])),
                "Référence {$demande->reference}",
            ),
            url:   "/visas/{$demande->id}",
            data:  ['demande_visa_id' => $demande->id],
        );

        return response()->json($this->present($demande->fresh()), Response::HTTP_CREATED);
    }

    /** PUT /demandes-visa/{demande} */
    public function update(Request $request, DemandeVisa $demande)
    {
        $data = $this->validated($request, false);

        DB::transaction(function () use ($demande, $data) {
            $demandeurs = $data['demandeurs'] ?? null;
            unset($data['demandeurs']);
            if (array_key_exists('fournisseur_id', $data) || array_key_exists('fournisseur_nom', $data)) {
                $data = array_merge($data, Fournisseur::pourVente($data, Reservation::TYPE_EVISA));
            }
            if (isset($data['statut'])) {
                $this->annulerSiBesoin($demande, $data['statut'], []);
                $this->applyStatutDates($demande, $data['statut']);
            }
            $demande->update($data);
            if (is_array($demandeurs)) {
                $this->syncDemandeurs($demande, $demandeurs);
            }
            $this->refreshMontant($demande);
            $this->ensureFacture($demande);
        });

        return response()->json($this->present($demande->fresh()));
    }

    /** DELETE /demandes-visa/{demande} — refusé si des paiements ont été encaissés. */
    public function destroy(DemandeVisa $demande)
    {
        $paye = Paiement::whereIn('facture_id', $demande->factures()->pluck('id'))->where('statut', 'recu')->exists();
        if ($paye) {
            return response()->json([
                'message' => 'Cette demande a des paiements encaissés : annulez-la (statut « Annulée ») au lieu de la supprimer.',
            ], 422);
        }
        DB::transaction(function () use ($demande) {
            $demande->factures()->update(['statut' => 'annule', 'motif_annulation' => 'Demande supprimée', 'annulee_le' => now()]);
            $demande->delete();
        });
        return response()->json(['message' => 'Demande supprimée.']);
    }

    /** PATCH /demandes-visa/{demande}/statut */
    public function statut(Request $request, DemandeVisa $demande)
    {
        $data = $request->validate(['statut' => ['required', Rule::in(DemandeVisa::STATUTS)], 'penalite' => ['nullable', 'numeric', 'min:0'], 'retour' => ['nullable', 'in:avoir,remboursement'],
            'mode_remboursement' => ['nullable', 'in:especes,carte,virement,wave,orange_money,free_money,cheque'], 'motif' => ['nullable', 'string', 'max:500']], [
            'statut.in' => 'Étape de dossier invalide.',
        ]);
        DB::transaction(function () use ($demande, $data) {
            $this->annulerSiBesoin($demande, $data['statut'], $data);
            $this->applyStatutDates($demande, $data['statut']);
            $demande->update(['statut' => $data['statut']]);
            $this->ensureFacture($demande);
        });
        return response()->json($this->present($demande->fresh()));
    }

    /**
     * PATCH /demandes-visa/{demande}/demandeurs/{demandeur}
     * Complète la fiche d'un demandeur (identité, passeport, coordonnées) depuis
     * la fiche de la demande, sans repasser par le formulaire du dossier.
     */
    public function demandeurUpdate(Request $request, DemandeVisa $demande, DemandeVisaDemandeur $demandeur)
    {
        abort_unless((int) $demandeur->demande_visa_id === (int) $demande->id, 404);
        $data = $request->validate([
            'nom'                  => ['sometimes', 'required', 'string', 'max:100'],
            'prenom'               => ['sometimes', 'nullable', 'string', 'max:100'],
            'sexe'                 => ['sometimes', 'nullable', Rule::in(['M', 'F'])],
            'date_naissance'       => ['sometimes', 'nullable', 'date', 'before:today'],
            'lieu_naissance'       => ['sometimes', 'nullable', 'string', 'max:120'],
            'nationalite'          => ['sometimes', 'nullable', 'string', 'max:80'],
            'profession'           => ['sometimes', 'nullable', 'string', 'max:120'],
            'situation_familiale'  => ['sometimes', 'nullable', 'string', 'max:30'],
            'telephone'            => ['sometimes', 'nullable', 'string', 'max:40', \App\Support\Saisie::TELEPHONE],
            'email'                => ['sometimes', 'nullable', \App\Support\Saisie::EMAIL, 'max:191'],
            'adresse'              => ['sometimes', 'nullable', 'string', 'max:255'],
            'passeport_numero'     => ['sometimes', 'nullable', 'string', 'max:40'],
            'passeport_delivrance' => ['sometimes', 'nullable', 'date'],
            'passeport_expiration' => ['sometimes', 'nullable', 'date'],
            'passeport_lieu'       => ['sometimes', 'nullable', 'string', 'max:120'],
            'notes'                => ['sometimes', 'nullable', 'string', 'max:2000'],
        ], [
            'nom.required'          => 'Le nom est requis.',
            'email.email'           => "L'email n'est pas valide.",
            'date_naissance.before' => 'La date de naissance est dans le futur.',
        ]);
        $demandeur->update($data);
        ClientIdentite::completer($demande->client, $demandeur->fresh()->only(['prenom', 'nom', 'date_naissance', 'passeport_numero', 'passeport_expiration', 'telephone']));
        return response()->json($this->present($demande->fresh()));
    }

    /** PATCH /demandes-visa/{demande}/demandeurs/{demandeur}/decision */
    public function decision(Request $request, DemandeVisa $demande, DemandeVisaDemandeur $demandeur)
    {
        abort_unless((int) $demandeur->demande_visa_id === (int) $demande->id, 404);
        $data = $request->validate([
            'decision'    => ['required', Rule::in(DemandeVisaDemandeur::DECISIONS)],
            'visa_numero' => ['nullable', 'string', 'max:60'],
            'visa_debut'  => ['nullable', 'date'],
            'visa_fin'    => ['nullable', 'date', 'after_or_equal:visa_debut'],
            'motif_refus' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($data['decision'] !== 'accorde') {
            $data += ['visa_numero' => null, 'visa_debut' => null, 'visa_fin' => null];
        }
        if ($data['decision'] !== 'refuse') {
            $data['motif_refus'] = null;
        }
        $avant = $demandeur->decision;
        $demandeur->update($data);

        // Décision rendue pour ce demandeur : toute l'équipe est prévenue
        if ($data['decision'] !== 'en_attente' && $data['decision'] !== $avant) {
            $nom = trim("{$demandeur->prenom} {$demandeur->nom}");
            $accorde = $data['decision'] === 'accorde';
            NotificationService::notifyAll(
                type:  $accorde ? 'visa_granted' : 'visa_refused',
                title: ($accorde ? 'Visa accordé pour ' : 'Visa refusé pour ') . $nom,
                body:  NotificationService::phrases(
                    implode(', ', array_filter([$demande->pays_destination, "demande {$demande->reference}"])),
                    $accorde
                        ? (empty($data['visa_numero']) ? null : "Visa n° {$data['visa_numero']}")
                        : (empty($data['motif_refus']) ? "Motif pas encore indiqué" : "Motif : {$data['motif_refus']}"),
                    'Prévenez le client',
                ),
                url:   "/visas/{$demande->id}",
                data:  ['demande_visa_id' => $demande->id, 'demandeur_id' => $demandeur->id],
            );
        }

        // Toutes les décisions rendues → le dossier passe à « Décision rendue »
        $demande->load('demandeurs');
        $toutesRendues = $demande->demandeurs->every(fn ($d) => $d->decision !== 'en_attente');
        if ($toutesRendues && in_array($demande->statut, [DemandeVisa::STATUT_CONSTITUTION, DemandeVisa::STATUT_DEPOSE, DemandeVisa::STATUT_EN_TRAITEMENT], true)) {
            $this->applyStatutDates($demande, DemandeVisa::STATUT_DECIDE);
            $demande->update(['statut' => DemandeVisa::STATUT_DECIDE]);
        }
        return response()->json($this->present($demande->fresh()));
    }

    /** POST /demandes-visa/{demande}/demandeurs/{demandeur}/photo */
    public function photo(Request $request, DemandeVisa $demande, DemandeVisaDemandeur $demandeur)
    {
        abort_unless((int) $demandeur->demande_visa_id === (int) $demande->id, 404);
        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:3072'],
        ], [
            'photo.required' => 'Aucune photo reçue.',
            'photo.mimes'    => 'Formats acceptés : JPG, PNG, WEBP.',
            'photo.max'      => 'La photo ne doit pas dépasser 3 Mo.',
        ]);
        if ($demandeur->photo_path && Storage::disk(self::DISK)->exists($demandeur->photo_path)) {
            Storage::disk(self::DISK)->delete($demandeur->photo_path);
        }
        $path = FichiersPrives::enregistrer($request->file('photo'), "visas/agency_{$demande->agency_id}/demande_{$demande->id}/photos", self::DISK);
        $demandeur->forceFill(['photo_path' => $path])->save();
        return response()->json(['has_photo' => true]);
    }

    /** GET /demandes-visa/{demande}/demandeurs/{demandeur}/photo */
    public function photoShow(DemandeVisa $demande, DemandeVisaDemandeur $demandeur)
    {
        abort_unless((int) $demandeur->demande_visa_id === (int) $demande->id && $demandeur->photo_path, 404);

        return FichiersPrives::reponse(self::DISK, $demandeur->photo_path, enLigne: true, entetes: ['Cache-Control' => 'private, max-age=300']);
    }

    /** DELETE /demandes-visa/{demande}/demandeurs/{demandeur}/photo */
    public function photoDestroy(DemandeVisa $demande, DemandeVisaDemandeur $demandeur)
    {
        abort_unless((int) $demandeur->demande_visa_id === (int) $demande->id, 404);
        if ($demandeur->photo_path && Storage::disk(self::DISK)->exists($demandeur->photo_path)) {
            Storage::disk(self::DISK)->delete($demandeur->photo_path);
        }
        $demandeur->forceFill(['photo_path' => null])->save();
        return response()->noContent();
    }

    /** GET /demandes-visa/{demande}/documents */
    public function documents(DemandeVisa $demande)
    {
        return EvisaDocumentResource::collection($demande->documents()->get());
    }

    /** POST /demandes-visa/{demande}/documents (multipart, demandeur_id facultatif) */
    public function documentStore(StoreEvisaDocumentRequest $request, DemandeVisa $demande)
    {
        $data = $request->validated();
        $demandeurId = $request->input('demandeur_id');
        if ($demandeurId !== null && $demandeurId !== '') {
            abort_unless($demande->demandeurs()->whereKey((int) $demandeurId)->exists(), 422, 'Ce demandeur ne fait pas partie de la demande.');
        }

        $file = $request->file('file');
        $path = FichiersPrives::enregistrer($file, "visas/agency_{$demande->agency_id}/demande_{$demande->id}", self::DISK);

        $document = EvisaDocument::create([
            'agency_id'       => $demande->agency_id,
            'demande_visa_id' => $demande->id,
            'demandeur_id'    => $demandeurId ? (int) $demandeurId : null,
            'client_id'       => $demande->client_id,
            'type'            => $data['type'],
            'label'           => $data['label'] ?? null,
            'path'            => $path,
            'disk'            => self::DISK,
            'original_name'   => $file->getClientOriginalName(),
            'mime_type'       => $file->getClientMimeType(),
            'size'            => $file->getSize(),
            'statut'          => $data['statut'] ?? EvisaDocument::STATUT_RECU,
            'uploaded_by'     => $request->user()?->id,
            'notes'           => $data['notes'] ?? null,
        ]);

        return (new EvisaDocumentResource($document))->response()->setStatusCode(201);
    }

    /** POST /demandes-visa/{demande}/encaisser */
    public function encaisser(Request $request, DemandeVisa $demande)
    {
        $data = $request->validate(['statut' => ['prohibited'], 'modes.*.statut' => ['prohibited']] + PaiementController::regles(), PaiementController::messages());
        DB::transaction(fn () => EncaissementService::encaisser($this->ensureFacture($demande), $data, $request->user()?->id));

        return response()->json($this->present($demande->fresh()), Response::HTTP_CREATED);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return $request->validate([
            'client_id'         => [$req, existsInTenant('clients')],
            'pays_destination'  => [$req, 'string', 'max:150'],
            'type_visa'         => ['sometimes', 'nullable', Rule::in(DemandeVisa::TYPES_VISA)],
            'date_voyage'       => ['sometimes', 'nullable', 'date'],
            'date_retour'       => ['sometimes', 'nullable', 'date', 'after_or_equal:date_voyage'],
            'duree_sejour'      => ['sometimes', 'nullable', 'string', 'max:100'],
            'statut'            => ['sometimes', Rule::in(DemandeVisa::STATUTS)],
            'frais_consulaires' => ['sometimes', 'numeric', 'min:0'],
            'frais_service'     => ['sometimes', 'numeric', 'min:0'],
            'notes'             => ['sometimes', 'nullable', 'string', 'max:5000'],
            'fournisseur_id'    => ['sometimes', 'nullable', 'integer'],
            'fournisseur_nom'   => ['sometimes', 'nullable', 'string', 'max:150'],

            'demandeurs'                        => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:50'],
            'demandeurs.*.id'                   => ['sometimes', 'nullable', 'integer'],
            'demandeurs.*.nom'                  => ['required', 'string', 'max:100'],
            'demandeurs.*.prenom'               => ['nullable', 'string', 'max:100'],
            'demandeurs.*.sexe'                 => ['nullable', Rule::in(['M', 'F'])],
            'demandeurs.*.date_naissance'       => ['nullable', 'date', 'before:today'],
            'demandeurs.*.lieu_naissance'       => ['nullable', 'string', 'max:120'],
            'demandeurs.*.nationalite'          => ['nullable', 'string', 'max:80'],
            'demandeurs.*.profession'           => ['nullable', 'string', 'max:120'],
            'demandeurs.*.situation_familiale'  => ['nullable', 'string', 'max:30'],
            'demandeurs.*.telephone'            => ['nullable', 'string', 'max:40'],
            'demandeurs.*.email'                => ['nullable', 'email', 'max:191'],
            'demandeurs.*.adresse'              => ['nullable', 'string', 'max:255'],
            'demandeurs.*.passeport_numero'     => ['nullable', 'string', 'max:40'],
            'demandeurs.*.passeport_delivrance' => ['nullable', 'date'],
            'demandeurs.*.passeport_expiration' => ['nullable', 'date'],
            'demandeurs.*.passeport_lieu'       => ['nullable', 'string', 'max:120'],
            'demandeurs.*.notes'                => ['nullable', 'string', 'max:2000'],
        ], [
            'client_id.required'             => 'Choisissez le client qui paie la demande.',
            'pays_destination.required'      => 'Indiquez le pays de destination.',
            'date_retour.after_or_equal'     => 'Le retour ne peut pas précéder le départ.',
            'demandeurs.required'            => 'Ajoutez au moins un demandeur.',
            'demandeurs.min'                 => 'Ajoutez au moins un demandeur.',
            'demandeurs.*.nom.required'      => 'Chaque demandeur doit avoir un nom.',
            'demandeurs.*.email.email'       => "L'email d'un demandeur n'est pas valide.",
            'demandeurs.*.date_naissance.before' => 'Une date de naissance est dans le futur.',
        ]);
    }

    /**
     * Synchronise les demandeurs : ceux qui ont un id sont mis à jour (photo,
     * pièces et décision conservées), les nouveaux sont créés, les absents supprimés.
     */
    private function syncDemandeurs(DemandeVisa $demande, array $demandeurs): void
    {
        $existants = $demande->demandeurs()->get()->keyBy('id');
        $gardes = [];
        foreach (array_values($demandeurs) as $i => $d) {
            $id = isset($d['id']) ? (int) $d['id'] : null;
            unset($d['id']);
            $d['position'] = $i;
            if ($id && $existants->has($id)) {
                $existants[$id]->update($d);
                $gardes[] = $id;
            } else {
                $gardes[] = $demande->demandeurs()->create(ClientIdentite::proposer($demande->client, $d))->id;
            }
        }
        foreach ($existants as $id => $d) {
            if (! in_array($id, $gardes, true)) {
                if ($d->photo_path && Storage::disk(self::DISK)->exists($d->photo_path)) {
                    Storage::disk(self::DISK)->delete($d->photo_path);
                }
                $d->delete();
            }
        }
        $demande->unsetRelation('demandeurs');
    }

    /** Dates des étapes, renseignées automatiquement au premier passage. */
    private function applyStatutDates(DemandeVisa $demande, string $statut): void
    {
        $today = now()->toDateString();
        $set = match ($statut) {
            DemandeVisa::STATUT_DEPOSE   => ['date_depot' => $demande->date_depot ?? $today],
            DemandeVisa::STATUT_DECIDE   => ['date_decision' => $demande->date_decision ?? $today, 'date_depot' => $demande->date_depot ?? $today],
            DemandeVisa::STATUT_RESTITUE => ['date_restitution' => $demande->date_restitution ?? $today],
            default                      => [],
        };
        if ($set) {
            $demande->forceFill($set);
        }
    }

    private function refreshMontant(DemandeVisa $demande): void
    {
        $nb = $demande->demandeurs()->count();
        // TVA arrondie au franc : un franc d'écart n'est pas un nouveau prix (voir PrixAchat)
        if ((float) $demande->tva_taux > 0 && $demande->montant_total !== null && abs($demande->montantCalcule($nb) - (float) $demande->montant_total) <= 1) {
            return;
        }
        $demande->forceFill(['montant_tva' => $demande->montantTva($nb), 'montant_total' => $demande->montantCalcule($nb)])->save();
    }

    /** Au passage à « annulée » : l'argent reçu est rendu, sauf la pénalité. */
    private function annulerSiBesoin(DemandeVisa $demande, string $statut, array $d): void
    {
        if ($statut === DemandeVisa::STATUT_ANNULE && $demande->statut !== DemandeVisa::STATUT_ANNULE) {
            FacturationService::solderVisa($demande, $d, auth()->id());
        }
    }

    /** Facture unique du dossier ; son montant suit celui de la demande (sauf si annulée). */
    public function ensureFacture(DemandeVisa $demande): Facture
    {
        $facture = $demande->factures()->latest('id')->first();
        $montant = (float) $demande->montant_total;

        if (! $facture) {
            return $demande->factures()->create([
                'agency_id'          => $demande->agency_id,
                'numero'             => Facture::generateNumero($demande->agency_id),
                'date_facture'       => now()->toDateString(),
                'statut'             => $demande->statut === DemandeVisa::STATUT_ANNULE ? 'annule' : 'emis',
            ] + $demande->montantsFacture());
        }
        $annulee = $demande->statut === DemandeVisa::STATUT_ANNULE;
        if ($annulee) {
            return $facture;
        }
        if ($facture->statut === 'annule' || $facture->nature !== Facture::DOSSIER) {
            // Dossier rouvert : sa facture redevient active, à son prix
            $facture->update(['statut' => 'emis', 'nature' => Facture::DOSSIER, 'motif_annulation' => null, 'annulee_le' => null, 'annulee_par' => null]);
        }
        if (abs((float) $facture->montant_total - $montant) > 0.01) {
            $paye = EncaissementService::paye($facture);
            if ($paye > $montant + 0.01) {
                EncaissementService::refus('Le client a déjà payé ' . EncaissementService::money($paye) . ' : le prix ne peut pas descendre en dessous.');
            }
            $facture->update($demande->montantsFacture());
        }
        PaiementObserver::syncStatut($facture);
        return $facture;
    }

    /** Référence « {PRÉFIXE}-VIS-{AAMMJJ}-{NNN} ». */
    private function assignReference(DemandeVisa $demande): void
    {
        if ($demande->reference) {
            return;
        }
        $agencyPrefix = Agency::find($demande->agency_id)?->ref_prefix ?? 'UT';
        $prefix = "{$agencyPrefix}-VIS-" . now()->format('ymd') . '-';
        $last = DemandeVisa::withTrashed()->where('reference', 'like', $prefix . '%')->orderByDesc('reference')->value('reference');
        $next = ($last && preg_match('/-(\d{3,})$/', $last, $m)) ? (int) $m[1] + 1 : 1;
        $demande->forceFill(['reference' => $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT)])->saveQuietly();
    }

    private function present(DemandeVisa $demande): array
    {
        $demande->load(['client:id,nom,prenom,telephone,email', 'demandeurs', 'documents', 'factures.paiements', 'dossier:id,reference,titre', DemandeVisa::AVEC_CREATEUR]);

        $facture = $demande->factures->where('statut', '!=', 'annule')->sortByDesc('id')->first() ?? $demande->factures->sortByDesc('id')->first();
        $paye = $facture ? (float) $facture->paiements->where('statut', 'recu')->sum('montant') : 0.0;
        $total = (float) $demande->montant_total;

        // Passeport valide au moins 6 mois après le retour (ou le départ)
        $repere = $demande->date_retour ?? $demande->date_voyage;
        $alertes = [];
        foreach ($demande->demandeurs as $d) {
            if (! $d->passeport_expiration) {
                continue;
            }
            $limite = Carbon::parse($repere ?? now())->addMonths(6);
            if ($d->passeport_expiration->lt($limite)) {
                $alertes[] = [
                    'demandeur_id' => $d->id,
                    'message'      => trim("{$d->prenom} {$d->nom}") . ' : passeport valable jusqu\'au '
                        . $d->passeport_expiration->format('d/m/Y') . ', moins de 6 mois après ' . ($repere ? 'le voyage' : "aujourd'hui") . '.',
                ];
            }
        }

        // Pièces requises reçues ou validées, par demandeur
        $pieces = [];
        foreach ($demande->demandeurs as $d) {
            $types = $demande->documents
                ->filter(fn ($doc) => (int) $doc->demandeur_id === (int) $d->id || ($doc->demandeur_id === null && $demande->demandeurs->count() === 1))
                ->whereIn('statut', [EvisaDocument::STATUT_RECU, EvisaDocument::STATUT_VALIDE])
                ->pluck('type')->unique()->values()->all();
            $pieces[$d->id] = [
                'requises'  => DemandeVisa::PIECES_REQUISES,
                'presentes' => array_values(array_intersect(DemandeVisa::PIECES_REQUISES, $types)),
            ];
        }

        $documents = EvisaDocumentResource::collection($demande->documents)->resolve();
        return array_merge($demande->toArray(), [
            'documents'     => $documents,
            'facture'       => $facture ? $facture->only(['id', 'numero', 'statut', 'montant_total', 'date_facture']) : null,
            'paiements'     => $facture ? $facture->paiements->sortByDesc('id')->values()->map->only(['id', 'montant', 'mode_paiement', 'reference', 'date_paiement', 'statut'])->all() : [],
            'paye'          => round($paye, 2),
            'reste'         => round(max(0, $total - $paye), 2),
            'alertes'       => $alertes,
            'pieces'        => $pieces,
        ]);
    }
}
