<?php

namespace App\Http\Controllers\API;

use App\Support\Coffre;
use App\Support\Createur;
use App\Http\Controllers\Controller;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\VoyageDepart;
use App\Services\Carnet;
use App\Services\InscriptionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Inscriptions aux voyages. Les règles (places, prix, argent) sont dans InscriptionService. */
class InscriptionController extends Controller
{
    /** GET /inscriptions?search=&statut=&impaye=1&a_traiter=1&depart_id=&client_id=&per_page= */
    public function index(Request $request)
    {
        $base = Inscription::query()->creePar($request->integer('cree_par') ?: null)
            ->when($request->filled('depart_id'), fn ($q) => $q->where('depart_id', (int) $request->get('depart_id')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', (int) $request->get('client_id')));
        if ($request->filled('search')) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->get('search'))) . '%';
            $base->where(fn ($w) => $w->where('reference', 'like', $like)
                ->orWhereHas('client', fn ($c) => $c->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)->orWhere('telephone', 'like', $like)
                    ->orWhereRaw("CONCAT(COALESCE(prenom,''),' ',COALESCE(nom,'')) like ?", [$like]))
                ->orWhereHas('voyageurs', fn ($v) => $v->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)->orWhere('passeport_index', Coffre::empreinte($request->get('search'))))
                ->orWhereHas('depart.voyage', fn ($v) => $v->where('nom', 'like', $like)));
        }
        $impayee = fn ($q) => $q->where('montant_du', '>', 0)->whereRaw('montant_du > ' . Inscription::SQL_PAYE . ' + 0.5');
        // Départ annulé dont le client n'est ni reporté ni annulé
        $aTraiter = fn ($q) => $q->where('statut', '!=', Inscription::ANNULEE)->whereHas('depart', fn ($d) => $d->where('statut', VoyageDepart::ANNULE));
        $counts = (clone $base)->toBase()->selectRaw('statut, count(*) as n')->groupBy('statut')->pluck('n', 'statut');
        $imp = $impayee(clone $base)->toBase()->selectRaw('count(*) as n, coalesce(sum(montant_du - ' . Inscription::SQL_PAYE . '), 0) as reste')->first();

        $q = (clone $base)->select('inscriptions.*')->selectRaw(Inscription::SQL_PAYE . ' as paye_calc')
            ->with(['client:id,nom,prenom,telephone,deleted_at', 'depart:id,voyage_id,date_depart,statut,deleted_at', 'depart.voyage:id,nom,categorie,deleted_at', 'lignes', Inscription::AVEC_CREATEUR])
            ->when(in_array($request->get('statut'), Inscription::STATUTS, true), fn ($q) => $q->where('statut', $request->get('statut')));
        if ($request->boolean('impaye')) {
            $impayee($q);
        }
        if ($request->boolean('a_traiter')) {
            $aTraiter($q);
        }
        $page = $q->orderByDesc('id')->paginate(min(100, max(1, (int) $request->get('per_page', 20))));
        $page->getCollection()->transform(fn (Inscription $i) => self::ligne($i));

        return response()->json(array_merge($page->toArray(), [
            'counts'  => $counts,
            'a_traiter' => $aTraiter(clone $base)->count(),
            'impayes' => ['nombre' => (int) $imp->n, 'reste' => round((float) $imp->reste, 2)],
        ]));
    }

    /** POST /inscriptions */
    public function store(Request $request)
    {
        $data = $request->validate([
            'depart_id'             => ['required', existsInTenant('voyage_departs')->whereNull('deleted_at')],
            'client_id'             => ['required', existsInTenant('clients')->whereNull('deleted_at')],
            'cle'                   => ['nullable', 'string', 'max:64'],
            'liste_attente'         => ['sometimes', 'boolean'],
            'lignes'                => ['required', 'array', 'min:1', 'max:30'],
            'lignes.*.tarif_id'     => ['required', 'integer'],
            'lignes.*.quantite'     => ['required', 'integer', 'min:0', 'max:500'],
            'acompte'               => ['sometimes', 'nullable', 'array'],
            'acompte.montant'       => ['nullable', 'numeric', 'min:0'],
            'acompte.mode_paiement' => ['required_with:acompte.montant', 'nullable', Rule::in(Paiement::MODES)],
            'acompte.reference'     => ['nullable', 'string', 'max:100'],
            'acompte.modes.*.statut' => ['prohibited'],
        ] + PaiementController::reglesModes('acompte.') + $this->reglesCommunes(), $this->messages());

        $i = InscriptionService::creer($data, (int) tenant_id(), $request->user()?->id);

        return response()->json($this->present($i->fresh()), 201);
    }

    /** GET /inscriptions/{inscription} */
    public function show(Inscription $inscription)
    {
        return response()->json($this->present($inscription));
    }

    /** PUT /inscriptions/{inscription} */
    public function update(Request $request, Inscription $inscription)
    {
        $data = $request->validate([
            'lignes'            => ['sometimes', 'array', 'min:1', 'max:30'],
            'lignes.*.id'       => ['nullable', 'integer'],
            'lignes.*.tarif_id' => ['nullable', 'integer'],
            'lignes.*.quantite' => ['required', 'integer', 'min:0', 'max:500'],
            'avoir_confirme'    => ['sometimes', 'boolean'],
        ] + $this->reglesCommunes(), $this->messages());

        return response()->json($this->present(InscriptionService::modifier($inscription, $data, $request->user()?->id)));
    }

    /** POST /inscriptions/{inscription}/confirmer */
    public function confirmer(Inscription $inscription)
    {
        return response()->json($this->present(InscriptionService::confirmer($inscription)));
    }

    /** POST /inscriptions/{inscription}/deplacer */
    public function deplacer(Request $request, Inscription $inscription)
    {
        $data = $request->validate(['depart_id' => ['required', existsInTenant('voyage_departs')->whereNull('deleted_at')]]);

        return response()->json($this->present(InscriptionService::deplacer($inscription, (int) $data['depart_id'])));
    }

    /** POST /inscriptions/{inscription}/annuler */
    public function annuler(Request $request, Inscription $inscription)
    {
        $data = $request->validate([
            'motif'              => ['nullable', 'string', 'max:500'],
            'penalite'           => ['nullable', 'numeric', 'min:0'],
            'retour'             => ['nullable', 'in:avoir,remboursement'],
            'mode_remboursement' => ['nullable', Rule::in(array_diff(Paiement::MODES, [Paiement::MODE_AVOIR]))],
        ]);

        return response()->json($this->present(InscriptionService::annuler($inscription, $data, $request->user()?->id)));
    }

    /** POST /inscriptions/{inscription}/encaisser */
    public function encaisser(Request $request, Inscription $inscription)
    {
        $data = $request->validate([
            'montant'       => ['required_without:modes', 'numeric', 'min:1'],
            'mode_paiement' => ['required_without:modes', Rule::in(Paiement::MODES)],
            'modes.*.statut' => ['prohibited'],
            'reference'     => ['nullable', 'string', 'max:100'],
            'notes'         => ['nullable', 'string', 'max:500'],
            'date_paiement' => ['nullable', 'date'],
        ] + PaiementController::reglesModes(), PaiementController::messages());
        InscriptionService::encaisser($inscription, $data, $request->user()?->id);

        return response()->json($this->present($inscription->fresh()), 201);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function reglesCommunes(): array
    {
        return [
            'remise'                       => ['sometimes', 'numeric', 'min:0'],
            'notes'                        => ['sometimes', 'nullable', 'string', 'max:5000'],
            'voyageurs'                    => ['sometimes', 'array', 'max:500'],
            'voyageurs.*.id'               => ['nullable', 'integer'],
            'voyageurs.*.nom'              => ['nullable', 'string', 'max:100'],
            'voyageurs.*.prenom'           => ['nullable', 'string', 'max:100'],
            'voyageurs.*.telephone'        => ['nullable', 'string', 'max:40', \App\Support\Saisie::TELEPHONE],
            'voyageurs.*.date_naissance'   => ['nullable', 'date', 'before:today'],
            'voyageurs.*.nationalite'      => ['nullable', 'string', 'max:60'],
            'voyageurs.*.passeport_numero' => ['nullable', 'string', 'max:40'],
            'voyageurs.*.passeport_expiration' => ['nullable', 'date'],
            'voyageurs.*.remarques'        => ['nullable', 'string', 'max:500'],
        ];
    }

    private function messages(): array
    {
        return [
            'depart_id.required' => 'Choisissez un départ.',
            'client_id.required' => 'Choisissez un client.',
            'lignes.required'    => 'Ajoutez au moins une personne.',
            'acompte.mode_paiement.required_with' => "Choisissez le mode de paiement de l'acompte.",
            'voyageurs.*.date_naissance.before'   => 'Une date de naissance est dans le futur.',
        ] + PaiementController::messagesModes('acompte.');
    }

    /** Ligne de liste (attend `paye_calc` dans la requête). */
    public static function ligne(Inscription $i): array
    {
        $paye = round((float) ($i->paye_calc ?? 0), 2);

        return [
            'id' => $i->id, 'reference' => $i->reference, 'statut' => $i->statut, 'nb_places' => $i->nb_places,
            'detail' => $i->lignes->map(fn ($l) => "{$l->libelle} ({$l->quantite})")->implode(', '),
            'montant_total' => $i->montant_total, 'montant_du' => $i->montant_du, 'paye' => $paye,
            'reste' => round(max(0, $i->montant_du - $paye), 2),
            'client' => $i->client ? ['id' => $i->client->id, 'nom' => trim("{$i->client->prenom} {$i->client->nom}"), 'telephone' => $i->client->telephone] : null,
            'depart' => $i->relationLoaded('depart') && $i->depart ? [
                'id' => $i->depart->id, 'date_depart' => $i->depart->date_depart?->toDateString(), 'statut' => $i->depart->statut,
                'voyage' => $i->depart->voyage?->only(['id', 'nom', 'categorie']),
            ] : null,
            'voyageurs' => $i->relationLoaded('voyageurs') ? $i->voyageurs->map(fn ($v) => trim("{$v->prenom} {$v->nom}"))->values() : [],
            'place_gardee_jusqu_au' => $i->place_gardee_jusqu_au?->toIso8601String(),
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    private function present(Inscription $i): array
    {
        $i->load(['client:id,nom,prenom,telephone,email,date_naissance,passeport_numero,passeport_expiration,deleted_at', 'depart.voyage', 'lignes', 'voyageurs', 'factures.paiements', 'dossier:id,reference,titre']);
        $facture = $i->factures->first();
        $paye = InscriptionService::paye($i);

        return array_merge($i->makeHidden(['factures', 'depart', 'createur'])->toArray(), [
            'depart'    => $i->depart ? VoyageController::resumeDepart($i->depart->loadSum(['inscriptions as prises' => fn ($q) => $q->where('statut', Inscription::INSCRIT)], 'nb_places'))
                + ['voyage' => $i->depart->voyage?->only(['id', 'nom', 'categorie', 'destination', 'duree', 'inclus', 'passeport_requis'])] : null,
            // Ce que le carnet de voyage contient déjà, et ce qui reste à réserver
            'carnet'    => $i->depart ? Carnet::etat($i) : null,
            'createur'  => Createur::de($i),
            'facture'   => $facture?->only(['id', 'numero', 'statut', 'montant_total', 'date_facture']),
            'paiements' => $facture ? $facture->paiements->sortByDesc('id')->values()->map->only(['id', 'montant', 'mode_paiement', 'reference', 'date_paiement', 'statut', 'notes'])->all() : [],
            'paye'      => $paye,
            'reste'     => round(max(0, $i->montant_du - $paye), 2),
        ]);
    }
}
