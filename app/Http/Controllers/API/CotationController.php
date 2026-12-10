<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Cotation;
use App\Models\CotationLigne;
use App\Models\Voyage;
use App\Services\CotationDepenseService;
use App\Services\InscriptionService;
use App\Support\CotationReglages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cotations de voyages (excursions, circuits, Oumrah…). Le calcul du prix est fait
 * par App\Services\CotationCalculator, à partir des réglages propres à l'agence.
 */
class CotationController extends Controller
{
    /** GET /cotations?search=&statut=&per_page= */
    public function index(Request $request)
    {
        $q = Cotation::query()
            ->with(['client:id,nom,prenom,telephone', Cotation::AVEC_CREATEUR])
            ->withCount('lignes')
            ->creePar($request->integer('cree_par') ?: null);

        if ($request->filled('search')) {
            $s = '%' . trim((string) $request->get('search')) . '%';
            $q->where(function ($w) use ($s) {
                $w->where('titre', 'like', $s)
                  ->orWhere('reference', 'like', $s)
                  ->orWhere('destination', 'like', $s)
                  ->orWhereHas('client', fn ($c) => $c->where('nom', 'like', $s)->orWhere('prenom', 'like', $s));
            });
        }

        // Compteurs des puces : même recherche, tous statuts
        $counts = (clone $q)->toBase()->reorder()->select('statut')->selectRaw('count(*) as n')->groupBy('statut')->pluck('n', 'statut')->map(fn ($n) => (int) $n);

        if (in_array($request->get('statut'), Cotation::STATUTS, true)) {
            $q->where('statut', $request->get('statut'));
        }

        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));
        return response()->json($q->orderByDesc('updated_at')->paginate($perPage)->toArray() + ['counts' => $counts]);
    }

    /** GET /cotations/{cotation} */
    public function show(Cotation $cotation)
    {
        return response()->json($this->present($cotation));
    }

    /** POST /cotations */
    public function store(Request $request)
    {
        $data = $this->validated($request, true);

        $cotation = DB::transaction(function () use ($data) {
            $lignes = $data['lignes'] ?? [];
            unset($data['lignes']);

            // Ce que la demande ne précise pas vient des réglages de l'agence
            $cotation = Cotation::create($data + CotationReglages::parametres(current_agency()) + ['statut' => 'brouillon']);
            $cotation->refresh();
            $this->assignReference($cotation);
            $this->syncLignes($cotation, $lignes);
            $cotation->refreshPrix();
            return $cotation;
        });

        return response()->json($this->present($cotation), Response::HTTP_CREATED);
    }

    /** PUT /cotations/{cotation} */
    public function update(Request $request, Cotation $cotation)
    {
        $data = $this->validated($request, false);

        DB::transaction(function () use ($cotation, $data) {
            $lignes = $data['lignes'] ?? null;
            unset($data['lignes']);

            $cotation->update($data);
            $this->assignReference($cotation);
            if (is_array($lignes)) {
                $this->syncLignes($cotation, $lignes);
            }
            $cotation->unsetRelation('lignes');
            $cotation->refreshPrix();
        });

        return response()->json($this->present($cotation->fresh()));
    }

    /** DELETE /cotations/{cotation} */
    public function destroy(Cotation $cotation)
    {
        $cotation->delete();
        return response()->json(['message' => 'Cotation supprimée.']);
    }

    /**
     * POST /cotations/{cotation}/dupliquer
     * Corps : { client_id?: int|null, titre?: string } : repart d'une cotation existante.
     */
    public function dupliquer(Request $request, Cotation $cotation)
    {
        $data = $request->validate([
            'client_id' => ['sometimes', 'nullable', existsInTenant('clients')],
            'titre'     => ['sometimes', 'string', 'max:200'],
        ]);

        $copy = DB::transaction(function () use ($cotation, $data) {
            $copy = $cotation->replicate(['reference', 'reservation_id', 'inscription_id', 'prix_par_pax', 'prix_total']);
            $copy->statut    = 'brouillon';
            $copy->titre     = $data['titre'] ?? $cotation->titre;
            $copy->client_id = array_key_exists('client_id', $data) ? $data['client_id'] : $cotation->client_id;
            $copy->valide_jusqu_au = null; // l'ancienne date de validité n'a plus de sens
            $copy->save();
            $this->assignReference($copy);

            foreach ($cotation->lignes as $l) {
                $copy->lignes()->create($l->only([
                    'position', 'categorie', 'prestation', 'fournisseur', 'unite',
                    'quantite', 'cout_unitaire', 'type', 'statut', 'note',
                ]));
            }
            $copy->refreshPrix();
            return $copy;
        });

        return response()->json($this->present($copy), Response::HTTP_CREATED);
    }

    /**
     * POST /cotations/{cotation}/convertir
     * Le client accepte : voyage sur mesure, départ privé et inscription (place, prix figé,
     * facture), plus les dépenses prévues. La cotation devient « acceptée ».
     */
    public function convertir(Cotation $cotation)
    {
        $deja = fn (?Cotation $c) => $c && ($c->inscription_id || $c->reservation_id);
        if ($deja($cotation)) {
            return response()->json(['message' => 'Cette cotation a déjà été acceptée.'], 422);
        }
        if (! $cotation->client_id) {
            return response()->json([
                'message' => 'Choisissez un client avant de créer son inscription.',
                'errors'  => ['client_id' => ["Client requis pour créer l'inscription."]],
            ], 422);
        }
        if (! $cotation->date_debut) {
            return response()->json([
                'message' => "Indiquez la date de départ du voyage avant de créer l'inscription.",
                'errors'  => ['date_debut' => ['Indiquez la date de départ du voyage.']],
            ], 422);
        }

        $depenses = 0;
        $inscription = DB::transaction(function () use ($cotation, $deja, &$depenses) {
            // Deux clics simultanés ne créent pas deux inscriptions
            $verrou = Cotation::whereKey($cotation->id)->lockForUpdate()->first();
            abort_if($deja($verrou), 422, 'Cette cotation a déjà été acceptée.');
            $cotation->loadMissing('lignes');
            $calcul = $cotation->calcul();

            $voyage = Voyage::create([
                'categorie' => 'Sur mesure', 'nom' => mb_substr($cotation->titre, 0, 150), 'destination' => $cotation->destination ? mb_substr($cotation->destination, 0, 150) : null,
                'inclus' => $cotation->inclus, 'conditions' => $cotation->conditions, 'actif' => false, 'sur_mesure' => true,
            ]);
            $depart = $voyage->departs()->create([
                'date_depart' => $cotation->date_debut, 'date_retour' => $cotation->date_fin, 'prive' => true, 'places' => null,
            ]);
            // Payants au prix par personne, gratuités à 0 ; le total est celui de la cotation
            $lignes = [];
            $exact = abs($calcul['prix_par_pax'] * $cotation->pax_payants - $calcul['prix_total']) < 0.5;
            $ajouter = function (string $libelle, float $prix, int $personnes, int $quantite) use ($voyage, &$lignes) {
                $lignes[] = ['tarif_id' => $voyage->tarifs()->create(compact('libelle', 'prix', 'personnes') + ['actif' => true])->id, 'quantite' => $quantite];
            };
            $ajouter('Voyageur', $exact ? $calcul['prix_par_pax'] : 0, 1, (int) $cotation->pax_payants);
            if (! $exact) {
                $ajouter('Prix du groupe', $calcul['prix_total'], 0, 1);
            }
            if ($cotation->gratuites > 0) {
                $ajouter('Gratuité', 0, 1, (int) $cotation->gratuites);
            }

            $inscription = InscriptionService::creer([
                'depart_id' => $depart->id, 'client_id' => $cotation->client_id, 'lignes' => $lignes, 'cle' => "cotation-{$cotation->id}",
                'notes' => "Inscription issue de la cotation {$cotation->reference}.",
            ], (int) $cotation->agency_id, auth()->id());
            $depenses = CotationDepenseService::creer($cotation, $depart, $inscription);
            $cotation->update(['inscription_id' => $inscription->id, 'statut' => 'acceptee']);

            return $inscription;
        });

        return response()->json([
            'message'     => 'Inscription créée à partir de la cotation.',
            'inscription' => $inscription->only(['id', 'reference', 'montant_total']),
            'depenses'    => $depenses,
            'cotation'    => $this->present($cotation->fresh()),
        ], Response::HTTP_CREATED);
    }

    /** GET /cotations/{cotation}/pdf — proposition client : service et prix total, rien de la cotation */
    public function pdf(Cotation $cotation)
    {
        $cotation->loadMissing(['lignes', 'client']);
        $agency = Agency::find($cotation->agency_id);

        $pdf = Pdf::loadView('pdf.cotation', [
            'cotation' => $cotation,
            'calcul'   => $cotation->calcul(),
            'agency'   => $agency,
            'logoPath' => $agency?->logoFilePath(),
        ])->setPaper('a4');

        $name = $cotation->reference ?: $cotation->id;
        return $pdf->stream("proposition-{$name}.pdf", ['Attachment' => false]);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'titre'           => [$req, 'string', 'max:200'],
            'client_id'       => ['sometimes', 'nullable', existsInTenant('clients')],
            'destination'     => ['sometimes', 'nullable', 'string', 'max:150'],
            'date_debut'      => ['sometimes', 'nullable', 'date'],
            'date_fin'        => ['sometimes', 'nullable', 'date', 'after_or_equal:date_debut'],
            'pax_payants'     => [$req, 'integer', 'min:1', 'max:1000'],
            'gratuites'       => ['sometimes', 'integer', 'min:0', 'max:200'],
            'gain_mode'       => ['sometimes', Rule::in(CotationReglages::MODES)],
            'gain_montant'    => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            'prix_impose'     => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'taux_eur'        => ['sometimes', 'numeric', 'min:0'],
            'marge_pct'       => ['sometimes', 'numeric', 'min:0', 'max:500'],
            'commission_pct'  => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'frais_dossier'   => ['sometimes', 'numeric', 'min:0'],
            'imprevus'        => ['sometimes', 'numeric', 'min:0'],
            'arrondi'         => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'valide_jusqu_au' => ['sometimes', 'nullable', 'date'],
            'statut'          => ['sometimes', Rule::in(Cotation::STATUTS)],
            'inclus'          => ['sometimes', 'nullable', 'string', 'max:5000'],
            'conditions'      => ['sometimes', 'nullable', 'string', 'max:5000'],
            'notes'           => ['sometimes', 'nullable', 'string', 'max:5000'],

            'lignes'                  => ['sometimes', 'array', 'max:200'],
            'lignes.*.categorie'      => ['nullable', 'string', 'max:60'],
            'lignes.*.prestation'     => ['required', 'string', 'max:255'],
            'lignes.*.fournisseur'    => ['nullable', 'string', 'max:150'],
            'lignes.*.unite'          => ['nullable', 'string', 'max:30'],
            'lignes.*.quantite'       => ['nullable', 'numeric', 'min:0'],
            'lignes.*.cout_unitaire'  => ['required', 'numeric', 'min:0'],
            'lignes.*.type'           => ['required', Rule::in(CotationLigne::TYPES)],
            'lignes.*.statut'         => ['nullable', Rule::in(CotationLigne::STATUTS)],
            'lignes.*.note'           => ['nullable', 'string', 'max:255'],
        ], [
            'titre.required'                 => 'Indiquez le nom du voyage.',
            'pax_payants.required'           => 'Indiquez le nombre de voyageurs.',
            'pax_payants.min'                => 'Il faut au moins 1 voyageur.',
            'date_fin.after_or_equal'        => 'La date de retour ne peut pas précéder la date de départ.',
            'lignes.*.prestation.required'   => 'Chaque ligne doit avoir une prestation.',
            'lignes.*.cout_unitaire.required' => 'Chaque ligne doit avoir un coût.',
        ]);
    }

    /** Remplace toutes les lignes par celles envoyées (ordre conservé). */
    private function syncLignes(Cotation $cotation, array $lignes): void
    {
        $cotation->lignes()->delete();
        foreach (array_values($lignes) as $i => $l) {
            $cotation->lignes()->create([
                'position'      => $i,
                'categorie'     => ($l['categorie'] ?? null) ?: null,
                'prestation'    => $l['prestation'],
                'fournisseur'   => $l['fournisseur'] ?? null,
                'unite'         => $l['unite'] ?? null,
                'quantite'      => $l['quantite'] ?? 1,
                'cout_unitaire' => $l['cout_unitaire'],
                'type'          => $l['type'],
                'statut'        => $l['statut'] ?? 'a_confirmer',
                'note'          => $l['note'] ?? null,
            ]);
        }
    }

    /** Référence « {PRÉFIXE}-COT-{AAMMJJ}-{NNN} ». */
    private function assignReference(Cotation $cotation): void
    {
        if ($cotation->reference) {
            return;
        }
        $agencyPrefix = Agency::find($cotation->agency_id)?->ref_prefix ?? 'UT';
        $prefix = "{$agencyPrefix}-COT-" . now()->format('ymd') . '-';

        $last = Cotation::withTrashed()->where('reference', 'like', $prefix . '%')->orderByDesc('reference')->value('reference');
        $next = ($last && preg_match('/-(\d{3,})$/', $last, $m)) ? (int) $m[1] + 1 : 1;

        $cotation->forceFill(['reference' => $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT)])->saveQuietly();
    }

    private function present(Cotation $cotation): array
    {
        $cotation->loadMissing(['client:id,nom,prenom,telephone,email', 'lignes', 'reservation:id,reference', 'inscription:id,reference', Cotation::AVEC_CREATEUR]);
        return $cotation->toArray() + ['calcul' => $cotation->calcul()];
    }
}
