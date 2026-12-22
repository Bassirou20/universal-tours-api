<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Inscription;
use App\Models\InscriptionLigne;
use App\Models\Voyage;
use App\Models\VoyageDepart;
use App\Models\VoyageTarif;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Programmes de voyage et leurs tarifs. */
class VoyageController extends Controller
{
    /** GET /voyages?search=&categorie=&actif=1&per_page= : liste + compteurs par catégorie. */
    public function index(Request $request)
    {
        $base = Voyage::query()->where('sur_mesure', false)->creePar($request->integer('cree_par') ?: null); // les voyages de cotation se voient par leur inscription
        if ($request->filled('search')) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->get('search'))) . '%';
            $base->where(fn ($w) => $w->where('nom', 'like', $like)->orWhere('destination', 'like', $like)->orWhere('categorie', 'like', $like));
        }
        if ($request->has('actif')) {
            $base->where('actif', $request->boolean('actif'));
        }
        $counts = (clone $base)->toBase()->selectRaw('categorie, count(*) as n')->groupBy('categorie')->pluck('n', 'categorie');

        $page = (clone $base)
            ->when($request->filled('categorie'), fn ($q) => $q->where('categorie', $request->get('categorie')))
            ->with(['tarifs', 'affiches:id,voyage_id,depart_id', Voyage::AVEC_CREATEUR])
            ->withCount(['departs as departs_a_venir' => fn ($q) => $q->whereDate('date_depart', '>=', now()->toDateString())->where('statut', '!=', VoyageDepart::ANNULE)])
            ->orderByDesc('actif')->orderBy('nom')
            ->paginate(min(100, max(1, (int) $request->get('per_page', 24))));

        // Prochain départ public de chaque programme, avec ses places
        $prochains = VoyageDepart::whereIn('voyage_id', $page->getCollection()->pluck('id'))
            ->whereDate('date_depart', '>=', now()->toDateString())
            ->where('statut', '!=', VoyageDepart::ANNULE)->where('prive', false)
            ->withSum(['inscriptions as prises' => fn ($q) => $q->where('statut', Inscription::INSCRIT)], 'nb_places')
            ->orderBy('date_depart')->get()->groupBy('voyage_id');

        $page->getCollection()->transform(function (Voyage $v) use ($prochains) {
            $d = $prochains->get($v->id)?->first();
            $actifs = $v->tarifs->where('actif', true);

            $affiche = $v->affiches->firstWhere('depart_id', $d?->id) ?? $v->affiches->firstWhere('depart_id', null) ?? $v->affiches->first();
            $v->unsetRelation('affiches');

            return array_merge($v->toArray(), [
                'affiche_id' => $affiche?->id,
                'prix_min' => $actifs->isEmpty() ? null : (float) $actifs->min('prix'),
                'prochain_depart' => $d ? self::resumeDepart($d) : null,
            ]);
        });

        return response()->json(array_merge($page->toArray(), ['counts' => $counts]));
    }

    /** GET /voyages/{voyage} */
    public function show(Voyage $voyage)
    {
        return response()->json($this->present($voyage));
    }

    /** POST /voyages */
    public function store(Request $request)
    {
        $data = $this->validated($request, true);
        $voyage = DB::transaction(function () use ($data) {
            $v = Voyage::create(array_diff_key($data, ['tarifs' => 1, 'premier_depart' => 1]));
            $this->syncTarifs($v, $data['tarifs']);
            if (! empty($data['premier_depart']['date_depart'])) {
                $v->departs()->create(['date_depart' => $data['premier_depart']['date_depart'], 'places' => $data['premier_depart']['places'] ?? null]);
            }

            return $v;
        });

        return response()->json($this->present($voyage->fresh()), 201);
    }

    /** PUT /voyages/{voyage} */
    public function update(Request $request, Voyage $voyage)
    {
        $data = $this->validated($request, false);
        DB::transaction(function () use ($voyage, $data) {
            $voyage->update(array_diff_key($data, ['tarifs' => 1, 'premier_depart' => 1]));
            if (isset($data['tarifs'])) {
                $this->syncTarifs($voyage, $data['tarifs']);
            }
        });

        return response()->json($this->present($voyage->fresh()));
    }

    /** DELETE /voyages/{voyage} : seulement sans inscription, sinon on le désactive. */
    public function destroy(Voyage $voyage)
    {
        if (Inscription::whereIn('depart_id', VoyageDepart::withTrashed()->where('voyage_id', $voyage->id)->pluck('id'))->exists()) {
            return response()->json(['message' => 'Ce voyage a des inscriptions : désactivez-le pour ne plus le vendre.'], 422);
        }
        DB::transaction(function () use ($voyage) {
            $voyage->affiches()->get()->each->delete();
            $voyage->departs()->get()->each->delete();
            $voyage->delete();
        });

        return response()->json(['message' => 'Voyage supprimé.']);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        $data = $request->validate([
            'categorie'   => [$req, 'string', 'max:60'],
            'nom'         => [$req, 'string', 'max:150'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:150'],
            'duree'       => ['sometimes', 'nullable', 'string', 'max:60'],
            'accroche'    => ['sometimes', 'nullable', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'inclus'      => ['sometimes', 'nullable', 'string', 'max:5000'],
            'conditions'  => ['sometimes', 'nullable', 'string', 'max:5000'],
            'infos_pratiques'   => ['sometimes', 'nullable', 'string', 'max:5000'],
            'passeport_requis'  => ['sometimes', 'boolean'],
            'programme'         => ['sometimes', 'nullable', 'array', 'max:60'],
            'programme.*.titre' => ['nullable', 'string', 'max:150'],
            'programme.*.texte' => ['nullable', 'string', 'max:3000'],
            'programme.*.photos'   => ['nullable', 'array', 'max:' . \App\Support\PhotosProgramme::MAX],
            'programme.*.photos.*' => ['string', \App\Support\PhotosProgramme::regle()],
            'actif'       => ['sometimes', 'boolean'],
            'premier_depart'             => ['sometimes', 'nullable', 'array'],
            'premier_depart.date_depart' => ['nullable', 'date', 'after_or_equal:today'],
            'premier_depart.places'      => ['nullable', 'integer', 'min:1', 'max:5000'],
            'tarifs'             => [$req, 'array', 'min:1', 'max:30'],
            'tarifs.*.id'        => ['sometimes', 'nullable', 'integer'],
            'tarifs.*.libelle'   => ['required', 'string', 'max:100'],
            'tarifs.*.prix'      => ['required', 'numeric', 'min:0', 'max:999999999'],
            'tarifs.*.personnes' => ['required', 'integer', 'min:0', 'max:50'],
            'tarifs.*.actif'     => ['sometimes', 'boolean'],
        ], [
            'nom.required'                => 'Donnez un nom au voyage.',
            'premier_depart.date_depart.after_or_equal' => 'La première date de départ est déjà passée.',
            'categorie.required'          => 'Choisissez une catégorie.',
            'tarifs.required'             => 'Ajoutez au moins un tarif.',
            'tarifs.min'                  => 'Ajoutez au moins un tarif.',
            'tarifs.*.libelle.required'   => 'Chaque tarif doit avoir un nom (Adulte, Enfant…).',
            'tarifs.*.prix.required'      => 'Chaque tarif doit avoir un prix.',
            'tarifs.*.personnes.required' => 'Indiquez combien de places prend chaque tarif.',
        ]);
        if (array_key_exists('programme', $data)) {
            // Les jours vides de la fin disparaissent ; un jour libre au milieu garde sa place
            $agence = (int) \App\Support\Tenant::id();
            $jours = array_map(fn ($j) => array_filter([
                'titre' => trim((string) ($j['titre'] ?? '')), 'texte' => trim((string) ($j['texte'] ?? '')),
                'photos' => \App\Support\PhotosProgramme::propres($agence, $j['photos'] ?? []),
            ], fn ($v, $k) => $k !== 'photos' || $v, ARRAY_FILTER_USE_BOTH), array_values((array) $data['programme']));
            while ($jours && end($jours)['titre'] === '' && end($jours)['texte'] === '' && empty(end($jours)['photos'])) {
                array_pop($jours);
            }
            $data['programme'] = $jours ?: null;
        }
        if ($creating) {
            $data['passeport_requis'] ??= Voyage::demandePasseport($data['categorie']);
        }

        return $data;
    }

    /** Un tarif déjà utilisé n'est jamais effacé : il est retiré de la vente. */
    private function syncTarifs(Voyage $v, array $tarifs): void
    {
        $existants = $v->tarifs()->get()->keyBy('id');
        $gardes = [];
        foreach (array_values($tarifs) as $i => $t) {
            $champs = ['libelle' => trim($t['libelle']), 'prix' => $t['prix'], 'personnes' => $t['personnes'], 'actif' => $t['actif'] ?? true, 'position' => $i];
            $id = (int) ($t['id'] ?? 0);
            if ($id && $existants->has($id)) {
                $existants[$id]->update($champs);
                $gardes[] = $id;
            } else {
                $gardes[] = $v->tarifs()->create($champs)->id;
            }
        }
        foreach ($existants->except($gardes) as $t) {
            InscriptionLigne::where('tarif_id', $t->id)->exists() ? $t->update(['actif' => false]) : $t->delete();
        }
        if (! VoyageTarif::where('voyage_id', $v->id)->where('actif', true)->exists()) {
            abort(response()->json(['message' => 'Gardez au moins un tarif en vente.'], 422));
        }
    }

    private function present(Voyage $v): array
    {
        $v->load(['tarifs', 'affiches', Voyage::AVEC_CREATEUR]);
        $departs = $v->departs()
            ->withSum(['inscriptions as prises' => fn ($q) => $q->where('statut', Inscription::INSCRIT)], 'nb_places')
            ->withCount(['inscriptions as en_attente' => fn ($q) => $q->where('statut', Inscription::ATTENTE)])
            ->get();

        return array_merge($v->toArray(), ['departs' => $departs->map(fn ($d) => self::resumeDepart($d))->values()]);
    }

    /** Départ avec ses places (attend `prises` chargé par withSum). */
    public static function resumeDepart(VoyageDepart $d): array
    {
        $prises = (int) ($d->prises ?? 0);

        return [
            'id' => $d->id, 'voyage_id' => $d->voyage_id,
            'date_depart' => $d->date_depart?->toDateString(), 'date_retour' => $d->date_retour?->toDateString(),
            'date_limite' => $d->date_limite?->toDateString(), 'rendez_vous' => $d->rendez_vous,
            'contact_sur_place' => $d->contact_sur_place,
            'statut' => $d->statut, 'prive' => $d->prive, 'passe' => $d->estPasse(), 'prix' => (object) ((array) $d->prix), 'notes' => $d->notes,
            'plan_paiement' => array_values((array) ($d->plan_paiement ?? [])),
            'places' => $d->places, 'prises' => $prises,
            'restantes' => $d->places === null ? null : max(0, $d->places - $prises),
            'en_attente' => (int) ($d->en_attente ?? 0),
        ];
    }
}
