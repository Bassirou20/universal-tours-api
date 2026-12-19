<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\DepartPrestation;
use App\Models\Inscription;
use App\Models\User;
use App\Models\Voyage;
use App\Models\VoyageDepart;
use App\Models\VoyageTarif;
use App\Services\Echeancier;
use App\Services\NotificationService;
use App\Services\PrestationsDepart;
use App\Services\VoyageursDepart;
use App\Support\FactureFilters;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Départs d'un voyage : dates, places, inscrits, bilan. */
class VoyageDepartController extends Controller
{
    /** GET /departs?periode=a_venir|passes|annules&search=&voyage_id=&per_page= */
    public function index(Request $request)
    {
        $auj = now()->toDateString();
        $base = VoyageDepart::query()
            ->when($request->filled('voyage_id'), fn ($q) => $q->where('voyage_id', (int) $request->get('voyage_id')));
        if ($request->filled('search')) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->get('search'))) . '%';
            $base->whereHas('voyage', fn ($v) => $v->where('nom', 'like', $like)->orWhere('destination', 'like', $like)->orWhere('categorie', 'like', $like));
        }
        $aVenir = fn ($q) => $q->whereDate('date_depart', '>=', $auj)->where('statut', '!=', VoyageDepart::ANNULE);
        $passes = fn ($q) => $q->whereDate('date_depart', '<', $auj)->where('statut', '!=', VoyageDepart::ANNULE);
        $annules = fn ($q) => $q->where('statut', VoyageDepart::ANNULE);
        $counts = [
            'a_venir' => $aVenir(clone $base)->count(),
            'passes'  => $passes(clone $base)->count(),
            'annules' => $annules(clone $base)->count(),
        ];

        $q = clone $base;
        match ($request->get('periode')) {
            'passes'  => $passes($q)->orderByDesc('date_depart'),
            'annules' => $annules($q)->orderByDesc('date_depart'),
            default   => $aVenir($q)->orderBy('date_depart'),
        };
        $page = $q->with('voyage:id,nom,categorie,duree,sur_mesure,deleted_at')
            ->withSum(['inscriptions as prises' => fn ($i) => $i->where('statut', Inscription::INSCRIT)], 'nb_places')
            ->withCount(['inscriptions as en_attente' => fn ($i) => $i->where('statut', Inscription::ATTENTE)])
            ->withSum(['inscriptions as du' => fn ($i) => $i], 'montant_du')
            ->selectSub($this->sqlPaye(), 'paye')
            ->withCount(['prestations' => fn ($p) => $p->actives(), 'prestations as prestations_ok' => fn ($p) => $p->actives()->where('depart_prestations.statut', DepartPrestation::RESERVEE)])
            ->paginate(min(100, max(1, (int) $request->get('per_page', 20))));

        $page->getCollection()->transform(fn (VoyageDepart $d) => array_merge(VoyageController::resumeDepart($d), [
            'voyage' => $d->voyage?->only(['id', 'nom', 'categorie', 'duree', 'sur_mesure']),
            'vendu'  => round((float) $d->du, 2),
            'reste'  => round(max(0, (float) $d->du - (float) $d->paye), 2),
            'production' => ['total' => (int) $d->prestations_count, 'reservees' => (int) $d->prestations_ok],
        ]));

        return response()->json(array_merge($page->toArray(), ['counts' => $counts]));
    }

    /**
     * POST /voyages/{voyage}/departs
     * `repetition` {frequence: semaine|quinzaine|mois, fois} crée la série d'un coup ; une
     * date qui a déjà un départ ouvert à tous n'est pas doublée.
     */
    public function store(Request $request, Voyage $voyage)
    {
        $data = $this->validated($request, $voyage, true);
        $rep = $request->validate([
            'repetition'           => ['sometimes', 'nullable', 'array'],
            'repetition.frequence' => ['required_with:repetition', 'in:semaine,quinzaine,mois'],
            'repetition.fois'      => ['required_with:repetition', 'integer', 'min:2', 'max:52'],
        ], ['repetition.fois.*' => 'Choisissez entre 2 et 52 départs.'])['repetition'] ?? null;

        $crees = DB::transaction(function () use ($data, $rep, $voyage) {
            if (! $rep) {
                return [$voyage->departs()->create($data)];
            }
            $prises = $voyage->departs()->where('prive', false)->where('statut', '!=', VoyageDepart::ANNULE)->get()
                ->map(fn (VoyageDepart $d) => $d->date_depart->toDateString())->all();
            $out = [];
            for ($i = 0; $i < (int) $rep['fois']; $i++) {
                $l = $data;
                foreach (['date_depart', 'date_retour', 'date_limite'] as $champ) {
                    if (! empty($data[$champ])) {
                        $c = Carbon::parse($data[$champ]);
                        $l[$champ] = ($rep['frequence'] === 'mois' ? $c->addMonthsNoOverflow($i) : $c->addWeeks($i * ($rep['frequence'] === 'quinzaine' ? 2 : 1)))->toDateString();
                    }
                }
                if (! in_array($l['date_depart'], $prises, true)) {
                    $out[] = $voyage->departs()->create($l);
                }
            }
            abort_if(! $out, 422, 'Toutes ces dates ont déjà un départ.');

            return $out;
        });

        return response()->json($this->present($crees[0]->fresh()) + ['crees' => count($crees)], 201);
    }

    /** GET /departs/{depart} */
    public function show(VoyageDepart $depart)
    {
        return response()->json($this->present($depart));
    }

    /** PUT /departs/{depart} */
    public function update(Request $request, VoyageDepart $depart)
    {
        $data = $this->validated($request, $depart->voyage, false);

        DB::transaction(function () use ($request, $depart, $data) {
            $d = VoyageDepart::whereKey($depart->id)->lockForUpdate()->first();
            if ($d->statut === VoyageDepart::ANNULE) {
                abort(response()->json(['message' => 'Ce départ est annulé : il ne peut plus être modifié.'], 422));
            }
            if (array_key_exists('places', $data) && $data['places'] !== $d->places) {
                $prises = $d->placesPrises();
                if ($data['places'] !== null && $data['places'] < $prises) {
                    abort(response()->json(['message' => "{$prises} places sont déjà prises : le départ ne peut pas en avoir moins."], 422));
                }
                // Dépasser le nombre de places prévu est une décision de responsable
                $augmente = $d->places !== null && ($data['places'] === null || $data['places'] > $d->places);
                if ($augmente && ! in_array($request->user()?->role, [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN], true)) {
                    abort(response()->json(['message' => 'Seul le propriétaire ou un administrateur peut augmenter le nombre de places.'], 403));
                }
            }
            $d->update($data);
        });

        return response()->json($this->present($depart->fresh()));
    }

    /** POST /departs/{depart}/annuler : les inscrits restent, à reporter ou à rendre un par un. */
    public function annuler(Request $request, VoyageDepart $depart)
    {
        $data = $request->validate(['motif' => ['nullable', 'string', 'max:500']]);
        if ($depart->statut === VoyageDepart::ANNULE) {
            return response()->json(['message' => 'Ce départ est déjà annulé.'], 422);
        }
        $depart->update(['statut' => VoyageDepart::ANNULE, 'annule_le' => now(), 'motif_annulation' => $data['motif'] ?? null]);
        $n = $depart->inscriptions()->where('statut', '!=', Inscription::ANNULEE)->count();
        NotificationService::notifyAll(
            type:  'depart_annule',
            title: "Départ annulé : {$depart->voyage?->nom}",
            body:  NotificationService::phrases(
                'Il était prévu le ' . $depart->date_depart->format('d/m/Y'),
                $depart->motif_annulation ? "Motif : {$depart->motif_annulation}" : null,
                $n ? NotificationService::pluriel($n, 'inscription') . ' à reporter sur un autre départ ou à rembourser' : "Personne n'était inscrit",
            ),
            url:   "/departs/{$depart->id}",
            data:  ['depart_id' => $depart->id],
        );

        return response()->json($this->present($depart->fresh()));
    }

    /** DELETE /departs/{depart} : seulement sans aucune inscription. */
    public function destroy(VoyageDepart $depart)
    {
        if ($depart->inscriptions()->exists()) {
            return response()->json(['message' => 'Ce départ a des inscriptions : annulez-le au lieu de le supprimer.'], 422);
        }
        $depart->delete();

        return response()->json(['message' => 'Départ supprimé.']);
    }

    /** GET /departs/{depart}/liste : liste des inscrits pour le guide (PDF, sans prix ni paiement). */
    public function liste(VoyageDepart $depart)
    {
        $depart->load(['voyage', 'inscriptions' => fn ($q) => $q->where('statut', Inscription::INSCRIT)->orderBy('id'), 'inscriptions.client', 'inscriptions.lignes', 'inscriptions.voyageurs']);
        $agency = Agency::find($depart->agency_id);

        return Pdf::loadView('pdf.depart_liste', ['depart' => $depart, 'agency' => $agency, 'logoPath' => $agency?->logoFilePath()])
            ->setPaper('a4')->stream('liste-' . $depart->date_depart->format('Y-m-d') . '.pdf', ['Attachment' => false]);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function validated(Request $request, Voyage $voyage, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'date_depart' => [$req, 'date'],
            'date_retour' => ['sometimes', 'nullable', 'date', 'after_or_equal:date_depart'],
            'date_limite' => ['sometimes', 'nullable', 'date', 'before_or_equal:date_depart'],
            'rendez_vous' => ['sometimes', 'nullable', 'string', 'max:190'],
            'contact_sur_place' => ['sometimes', 'nullable', 'string', 'max:190'],
            'places'      => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5000'],
            'statut'      => ['sometimes', 'in:ouvert,ferme'],
            'prive'       => ['sometimes', 'boolean'],
            'notes'       => ['sometimes', 'nullable', 'string', 'max:5000'],
            'prix'        => ['sometimes', 'nullable', 'array'],
            'prix.*'      => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            ...Echeancier::reglesPlan(),
        ], [
            'plan_paiement.*.pourcentage.*' => 'Chaque part du plan est un pourcentage entre 1 et 100.',
            'plan_paiement.*.jours.*'       => 'Indiquez combien de jours avant le départ (400 au plus).',
            'date_depart.required'        => 'Indiquez la date de départ.',
            'date_retour.after_or_equal'  => 'Le retour ne peut pas précéder le départ.',
            'date_limite.before_or_equal' => "La date limite d'inscription doit précéder le départ.",
            'places.min'                  => 'Indiquez au moins une place, ou laissez vide pour ne pas limiter.',
        ]);
        if (array_key_exists('prix', $data)) {
            $ids = VoyageTarif::where('voyage_id', $voyage->id)->pluck('id')->map(fn ($i) => (string) $i)->all();
            $data['prix'] = collect((array) $data['prix'])->filter(fn ($p, $id) => $p !== null && in_array((string) $id, $ids, true))
                ->map(fn ($p) => round((float) $p, 2))->all() ?: null;
        }
        if (array_key_exists('plan_paiement', $data)) {
            $data['plan_paiement'] = Echeancier::verifierPlan($data['plan_paiement']);
        }

        return $data;
    }

    /** Ce que ce client doit payer ensuite, quand il paie en plusieurs fois. */
    private static function prochaineEcheance(Inscription $i): ?array
    {
        $f = $i->statut === Inscription::INSCRIT ? $i->factures->whereNotIn('statut', FactureFilters::INACTIVES)->first() : null;
        $e = $f ? collect(Echeancier::etats($f, (float) $i->paye_calc))->firstWhere('etat', '!=', 'payee') : null;

        return $e ? ['date' => $e['date'], 'montant' => $e['reste'], 'en_retard' => $e['etat'] === 'en_retard'] : null;
    }

    private function sqlPaye(): \Closure
    {
        return fn ($q) => $q->from('paiements')->join('factures', 'factures.id', '=', 'paiements.facture_id')
            ->join('inscriptions', 'inscriptions.id', '=', 'factures.inscription_id')
            ->whereColumn('inscriptions.depart_id', 'voyage_departs.id')->where('paiements.statut', 'recu')
            ->selectRaw('coalesce(sum(paiements.montant), 0)');
    }

    private function present(VoyageDepart $depart): array
    {
        $d = VoyageDepart::whereKey($depart->id)
            ->withSum(['inscriptions as prises' => fn ($q) => $q->where('statut', Inscription::INSCRIT)], 'nb_places')
            ->withCount(['inscriptions as en_attente' => fn ($q) => $q->where('statut', Inscription::ATTENTE)])
            ->with(['voyage.tarifs'])->firstOrFail();

        $inscriptions = $d->inscriptions()->select('inscriptions.*')->selectRaw(Inscription::SQL_PAYE . ' as paye_calc')
            ->with(['client:id,nom,prenom,telephone,date_naissance,passeport_numero,passeport_expiration,deleted_at', 'lignes', 'voyageurs', 'factures.echeances'])
            ->orderByRaw("field(statut, 'inscrit', 'attente', 'annulee')")->orderBy('id')->get();
        $voyageurs = VoyageursDepart::parInscription($d, $inscriptions);
        $inscriptions = collect($inscriptions->all())->map(fn (Inscription $i) => InscriptionController::ligne($i) + ['prochaine_echeance' => self::prochaineEcheance($i)]);

        $vendu = round((float) $inscriptions->sum('montant_du'), 2);
        $encaisse = round((float) $inscriptions->sum('paye'), 2);
        $module = Agency::find($d->agency_id)?->hasModule('suppliers_expenses') ?? false;
        $depenses = $module ? $d->depenses()->orderByDesc('date_depense')->get(['id', 'date_depense', 'categorie', 'libelle', 'fournisseur_nom', 'montant', 'statut']) : collect();
        $couts = round((float) $depenses->sum('montant'), 2);
        $prestations = collect($d->prestations()->with(['depense', 'inscription.client'])->orderByRaw('date_debut is null')->orderBy('date_debut')->orderBy('heure')->orderBy('id')->get()->all())
            ->map(fn (DepartPrestation $p) => PrestationsDepart::presenter($p, $module));
        $modele = $prestations->isEmpty() ? PrestationsDepart::departModele($d) : null;

        return array_merge(VoyageController::resumeDepart($d), [
            'voyage'           => $d->voyage?->only(['id', 'nom', 'categorie', 'destination', 'duree', 'actif', 'sur_mesure', 'passeport_requis']),
            'tarifs'           => $d->voyage?->tarifs->map(fn ($t) => $t->only(['id', 'libelle', 'personnes', 'actif']) + ['prix' => $d->prixDe($t), 'prix_base' => $t->prix])->values() ?? [],
            'motif_annulation' => $d->motif_annulation,
            'inscriptions'     => $inscriptions->values(),
            'bilan'            => [
                'vendu' => $vendu, 'encaisse' => $encaisse, 'reste' => round((float) $inscriptions->sum('reste'), 2),
                'couts' => $module ? $couts : null, 'benefice' => $module ? round($vendu - $couts, 2) : null,
            ],
            'depenses'         => $depenses,
            'module_depenses'  => $module,
            'voyageurs'        => $voyageurs,
            'prestations'      => $prestations,
            // Ce qui peut être repris sans rien retaper
            'reprise'          => [
                'couts'     => $module ? PrestationsDepart::coutsSansPrestation($d)->count() : 0,
                'precedent' => $modele ? ['date_depart' => $modele->date_depart->toDateString(), 'nombre' => $modele->prestations()->whereNull('inscription_id')->count()] : null,
            ],
        ]);
    }
}
