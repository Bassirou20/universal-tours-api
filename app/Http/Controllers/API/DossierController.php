<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\DemandeVisa;
use App\Models\Dossier;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Dossiers;
use App\Services\FactureDossier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Dossiers clients : regrouper les achats d'un client pour un même voyage, et, si l'agence
 * le veut, leur donner une facture unique (voir App\Services\FactureDossier).
 */
class DossierController extends Controller
{
    /** GET /dossiers?search=&client_id=&page= */
    public function index(Request $request)
    {
        $data = $request->validate([
            'search'    => ['nullable', 'string', 'max:100'],
            'client_id' => ['nullable', 'integer'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = Dossier::query()->with(Dossier::AVEC_CREATEUR)->latest('id')->creePar($request->integer('cree_par') ?: null);
        if (! empty($data['client_id'])) {
            $q->where('client_id', $data['client_id']);
        }
        foreach (array_slice(preg_split('/\s+/', trim((string) ($data['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $mot) {
            $like = '%' . addcslashes($mot, '%_\\') . '%';
            $q->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('titre', 'like', $like)
                ->orWhereHas('client', fn ($c) => $c->whereRaw("concat_ws(' ', prenom, nom, telephone, email) like ?", [$like]))
                ->orWhereHas('reservations', fn ($r) => $r->where('reference', 'like', $like))
                ->orWhereHas('visas', fn ($r) => $r->where('reference', 'like', $like))
                ->orWhereHas('inscriptions', fn ($r) => $r->where('reference', 'like', $like)));
        }

        $p = $q->paginate((int) ($data['per_page'] ?? 20));
        Dossiers::charger($p->getCollection());
        $p->setCollection($p->getCollection()->map(fn (Dossier $d) => Dossiers::resume($d)));

        return response()->json($p->toArray() + ['suggestions' => empty($data['client_id']) ? Dossiers::nombreSuggestions() : null]);
    }

    /** POST /dossiers {client_id, titre?, notes?, elements?: [{type, id}]} */
    public function store(Request $request)
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer'],
            'titre'     => ['nullable', 'string', 'max:150'],
            'notes'     => ['nullable', 'string', 'max:5000'],
            'elements'        => ['sometimes', 'array', 'max:30'],
            'elements.*.type' => ['required', Rule::in(Dossiers::TYPES)],
            'elements.*.id'   => ['required', 'integer'],
        ], $this->messages());
        $client = Client::query()->find($data['client_id']);
        abort_unless($client, 422, "Ce client n'existe plus.");

        $d = Dossiers::creer($client, $this->texte($data['titre'] ?? null), $this->texte($data['notes'] ?? null), $data['elements'] ?? [], $request->user()?->id);

        return response()->json($this->present($d), 201);
    }

    public function show(Dossier $dossier)
    {
        return response()->json($this->present($dossier));
    }

    /** PUT /dossiers/{dossier} {titre?, notes?} : le client ne change pas (ses achats suivent sa fiche). */
    public function update(Request $request, Dossier $dossier)
    {
        $data = $request->validate([
            'titre' => ['sometimes', 'nullable', 'string', 'max:150'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        $dossier->update(array_map(fn ($v) => $this->texte($v), $data));

        return response()->json($this->present($dossier));
    }

    /** DELETE /dossiers/{dossier} : les éléments restent tels quels, ils sortent seulement du dossier. */
    public function destroy(Dossier $dossier)
    {
        if ($f = $dossier->factureActive()) {
            return response()->json(['message' => "Ce dossier a sa facture ({$f->numero}) : annulez-la d'abord, chaque achat retrouvera la sienne."], 422);
        }
        foreach (['reservations', 'visas', 'inscriptions'] as $rel) {
            $dossier->{$rel}()->update(['dossier_id' => null]);
        }
        $dossier->delete();

        return response()->noContent();
    }

    /** POST /dossiers/{dossier}/elements {elements: [{type, id}]} */
    public function ajouter(Request $request, Dossier $dossier)
    {
        $data = $request->validate(['elements' => ['required', 'array', 'min:1', 'max:30'], 'elements.*.type' => ['required', Rule::in(Dossiers::TYPES)], 'elements.*.id' => ['required', 'integer']], $this->messages());
        $n = Dossiers::rattacher($dossier, $data['elements']);
        if ($n > 0) {
            ActivityLog::record('updated', "Dossier {$dossier->reference} : " . ($n > 1 ? "{$n} éléments ajoutés" : '1 élément ajouté'), $dossier);
        }

        return response()->json($this->present($dossier->fresh()));
    }

    /** DELETE /dossiers/{dossier}/elements/{type}/{id} */
    public function retirer(Dossier $dossier, string $type, int $id)
    {
        abort_unless(in_array($type, Dossiers::TYPES, true), 404);
        Dossiers::retirer($dossier, $type, $id);
        ActivityLog::record('updated', "Dossier {$dossier->reference} : un élément retiré", $dossier);

        return response()->json($this->present($dossier->fresh()));
    }

    /** POST /dossiers/{dossier}/facture : une seule facture pour tout le dossier. */
    public function facturer(Request $request, Dossier $dossier)
    {
        FactureDossier::creer($dossier, $request->user()?->id);

        return response()->json($this->present($dossier->fresh()), 201);
    }

    /** DELETE /dossiers/{dossier}/facture {motif} : chaque achat retrouve sa facture (responsables). */
    public function defacturer(Request $request, Dossier $dossier)
    {
        abort_unless(in_array($request->user()?->role, [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN], true), 403, 'Seul un responsable peut annuler la facture du dossier.');
        $data = $request->validate(['motif' => ['nullable', 'string', 'max:500']]);
        $f = $dossier->factureActive();
        abort_unless((bool) $f, 404, "Ce dossier n'a pas de facture.");
        FactureDossier::degrouper($f, $data['motif'] ?? null, $request->user()?->id);

        return response()->json($this->present($dossier->fresh()));
    }

    /** GET /dossiers/{dossier}/a-ajouter : les autres achats du client, hors annulés. */
    public function candidats(Dossier $dossier)
    {
        $c = $dossier->client_id;
        $hors = fn ($q) => $q->where('client_id', $c)->where(fn ($w) => $w->whereNull('dossier_id')->orWhere('dossier_id', '!=', $dossier->id));
        $dans = fn ($m) => $m->dossier ? $m->dossier->only(['id', 'reference', 'titre']) : null;

        $liste = collect()
            ->concat($hors(Reservation::query())->where('statut', '!=', Reservation::STATUT_ANNULE)
                ->with(['flightDetails', 'hotelDetails', 'carDetails', 'assuranceDetails', 'factures.paiements', 'dossier:id,reference,titre'])->latest('id')->limit(60)->get()
                ->map(fn ($r) => Dossiers::deReservation($r) + ['dossier' => $dans($r)]))
            ->concat($hors(DemandeVisa::query())->where('statut', '!=', DemandeVisa::STATUT_ANNULE)
                ->with(['factures.paiements', 'dossier:id,reference,titre'])->latest('id')->limit(30)->get()
                ->map(fn ($v) => Dossiers::deVisa($v) + ['dossier' => $dans($v)]))
            ->concat($hors(Inscription::query())->where('statut', '!=', Inscription::ANNULEE)
                ->with(['depart.voyage', 'factures.paiements', 'dossier:id,reference,titre'])->latest('id')->limit(30)->get()
                ->map(fn ($i) => Dossiers::deInscription($i) + ['dossier' => $dans($i)]))
            // Les plus récents d'abord, ceux déjà rangés ailleurs à la fin
            ->sortBy([fn ($a, $b) => (bool) $a['dossier'] <=> (bool) $b['dossier'], fn ($a, $b) => strcmp((string) $b['cree_le'], (string) $a['cree_le'])])
            ->values();

        return response()->json(['data' => $liste->all()]);
    }

    /** GET /dossiers/suggestions */
    public function suggestions()
    {
        return response()->json(Dossiers::suggestions());
    }

    /** POST /dossiers/suggestions/ignorer {cle} */
    public function ignorer(Request $request)
    {
        $data = $request->validate(['cle' => ['required', 'string', 'max:40']]);
        Dossiers::ignorer($data['cle']);

        return response()->noContent();
    }

    private function present(Dossier $d): array
    {
        Dossiers::charger($d);
        return Dossiers::resume($d, true);
    }

    private function texte(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    private function messages(): array
    {
        return [
            'client_id.required'     => 'Choisissez le client du dossier.',
            'elements.*.type.in'     => "Type d'élément inconnu.",
            'elements.required'      => 'Choisissez au moins un élément à ajouter.',
            'elements.max'           => 'Trente éléments au plus à la fois.',
        ];
    }
}
