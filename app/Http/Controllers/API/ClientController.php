<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Http\Resources\ClientResource;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\DemandeVisa;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ClientFusion;
use App\Models\Facture;
use App\Support\ClientFilters;
use App\Support\FactureFilters;
use App\Support\ReservationFilters;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\ClientsImport;
use App\Exports\ClientsExport;
use App\Http\Requests\ImportClientsExcelRequest;
use Symfony\Component\HttpFoundation\Response;

class ClientController extends Controller
{
    /**
     * GET /clients?search=&tri=alpha|recent|du|depart|activite&filtre=&per_page=
     * Avec ?resume=1 : reste dû, prochain départ, activité, et compteurs des filtres.
     */
    public function index(Request $request)
    {
        $base = ClientFilters::search(Client::query()->creePar($request->integer('cree_par') ?: null), (string) $request->get('search'));
        $resume = $request->boolean('resume');
        $q = ClientFilters::filtrer((clone $base)->select('clients.*')->with(Client::AVEC_CREATEUR), $request->get('filtre'));
        if ($resume) {
            $q->selectRaw(ClientFilters::sqlReste() . ' as reste')->selectRaw(ClientFilters::sqlDepart() . ' as depart_le')
                ->selectRaw(ClientFilters::sqlActivite() . ' as activite_le')->selectRaw(ClientFilters::sqlDossiers() . ' as dossiers');
        }
        $page = ClientFilters::trier($q, $request->get('tri'))->paginate(min(200, max(1, (int) $request->get('per_page', 10))));

        // On transforme les items « in-place » pour conserver la forme native
        // du paginator Laravel (current_page, data, last_page, total, …) attendue
        // par normalizePaged côté frontend, tout en passant chaque modèle par
        // ClientResource (contrat de sortie maîtrisé, pas de sur-exposition).
        $page->getCollection()->transform(fn (Client $c) => $resume ? (new ClientResource($c))->resolve() + [
            'reste' => round((float) $c->reste, 2), 'prochain_depart' => $c->depart_le, 'derniere_activite' => $c->activite_le, 'dossiers' => (int) $c->dossiers,
        ] : new ClientResource($c));

        if (! $resume) {
            return $page;
        }

        return response()->json(array_merge($page->toArray(), [
            'counts'        => collect(ClientFilters::FILTRES)->mapWithKeys(fn ($f) => [$f => ClientFilters::filtrer(clone $base, $f)->count()]),
            'tous'          => (clone $base)->count(),
            'nouveaux_mois' => Client::where('created_at', '>=', now()->startOfMonth())->count(),
        ]));
    }

    /** GET /clients/verifier?telephone=&email=&nom=&prenom=&sauf= : fiches qui ressemblent, avant d'en créer une. */
    public function verifier(Request $request)
    {
        $tel = ClientFilters::cleTelephone($request->get('telephone'));
        $email = mb_strtolower(trim((string) $request->get('email')));
        $nom = ClientFilters::cleNom($request->get('prenom'), $request->get('nom'));
        if (! $tel && ! $email && ! $nom) {
            return response()->json([]);
        }
        $out = Client::query()->when($request->filled('sauf'), fn ($q) => $q->whereKeyNot((int) $request->get('sauf')))
            ->get(['id', 'nom', 'prenom', 'telephone', 'email'])
            ->map(fn (Client $c) => ['id' => $c->id, 'nom' => trim("{$c->prenom} {$c->nom}"), 'telephone' => $c->telephone, 'email' => $c->email, 'raison' => match (true) {
                $tel && ClientFilters::cleTelephone($c->telephone) === $tel => 'telephone',
                $email !== '' && mb_strtolower((string) $c->email) === $email => 'email',
                $nom && ClientFilters::cleNom($c->prenom, $c->nom) === $nom => 'nom',
                default => null,
            }])->whereNotNull('raison')->take(5)->values();

        return response()->json($out);
    }

    /** GET /clients/doublons : groupes de fiches au même téléphone, email ou nom. */
    public function doublons()
    {
        $clients = Client::query()->select('clients.*')->selectRaw(ClientFilters::sqlDossiers() . ' as dossiers')->orderBy('id')->get();
        $clients = $clients->toBase();
        $ignores = (array) (current_agency()?->doublons_ignores ?? []);
        $vus = [];
        $groupes = [];
        foreach ([
            'telephone' => fn ($c) => ClientFilters::cleTelephone($c->telephone),
            'email'     => fn ($c) => $c->email ? mb_strtolower($c->email) : null,
            'nom'       => fn ($c) => ClientFilters::cleNom($c->prenom, $c->nom),
        ] as $raison => $cle) {
            foreach ($clients->groupBy(fn ($c) => (string) $cle($c))->except('') as $g) {
                $ids = $g->pluck('id')->sort()->values();
                // La clé change si une nouvelle fiche rejoint le groupe : il est alors montré de nouveau
                $id = sha1($raison . ':' . $ids->implode(','));
                if ($g->count() < 2 || collect($vus)->contains(fn ($v) => $ids->diff($v)->isEmpty()) || in_array($id, $ignores, true)) {
                    continue;
                }
                $vus[] = $ids;
                $groupes[] = ['cle' => $id, 'raison' => $raison, 'clients' => $g->map(fn ($c) => [
                    'id' => $c->id, 'nom' => trim("{$c->prenom} {$c->nom}"), 'telephone' => $c->telephone, 'email' => $c->email,
                    'dossiers' => (int) $c->dossiers, 'created_at' => $c->created_at?->toIso8601String(),
                ])->values()];
            }
        }

        return response()->json(array_slice($groupes, 0, 100));
    }

    /** POST /clients/doublons/ignorer : ce ne sont pas des doublons (une famille, par exemple). */
    public function ignorerDoublon(Request $request)
    {
        $data = $request->validate(['cle' => ['required', 'string', 'size:40']]);
        $a = current_agency();
        abort_unless((bool) $a, 422, 'Aucune agence sélectionnée.');
        $a->update(['doublons_ignores' => array_slice(array_values(array_unique([...(array) ($a->doublons_ignores ?? []), $data['cle']])), -500)]);

        return response()->json(['ok' => true]);
    }

    /** POST /clients/{client}/fusionner {absorber} : réservé aux responsables. */
    public function fusionner(Request $request, Client $client)
    {
        $data = $request->validate(['absorber' => ['required', 'integer', existsInTenant('clients')->whereNull('deleted_at'), 'not_in:' . $client->id]], [
            'absorber.not_in' => 'Choisissez deux fiches différentes.', 'absorber.exists' => "Cette fiche n'existe plus.",
        ]);
        $r = ClientFusion::fusionner($client, Client::findOrFail($data['absorber']));

        return response()->json(['dossiers' => $r['dossiers'], 'client' => new ClientResource($r['client'])]);
    }

    public function store(StoreClientRequest $request)
    {
        $client = Client::create($request->validated());
        return (new ClientResource($client))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Client $client)
    {
        return new ClientResource($client->load(Client::AVEC_CREATEUR));
    }

    public function update(UpdateClientRequest $request, Client $client)
    {
        $client->update($request->validated());
        return new ClientResource($client);
    }

    public function destroy(Client $client)
    {
        if (! in_array(auth()->user()?->role, [User::ROLE_OWNER, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN], true)) {
            return response()->json(['message' => 'Seul un responsable peut supprimer un client.'], 403);
        }
        foreach (ClientFusion::TABLES as $table) {
            if (DB::table($table)->where('client_id', $client->id)->exists()) {
                return response()->json(['message' => 'Ce client a des dossiers : il ne peut pas être supprimé. S\'il est en double, fusionnez ses fiches.'], 422);
            }
        }
        $client->delete();

        return response()->noContent();
    }

    public function import(Request $request)
    {
        $request->validate(['excel' => 'required|file|mimes:xlsx,csv,xls|max:5120'], ['excel.max' => 'Le fichier ne doit pas dépasser 5 Mo.']);
        Excel::import(new ClientsImport, $request->file('excel'));
        return response()->json(['message' => 'Import terminé']);
    }

    public function export(Request $request)
    {
        return Excel::download(new ClientsExport($request), 'clients.xlsx');
    }

    public function reservations(Client $client, Request $request)
{
    $q = $client->reservations()
        ->with([
            'produit',
            'forfait',
            'participants',
            'flightDetails',
            'assuranceDetails',
            'evisaDetails',
            'hotelDetails',
            'carDetails',
            'factures.paiements',
        ])
        ->orderByDesc('created_at');

    // Filtres optionnels
    if ($request->filled('statut')) {
        $q->where('statut', $request->input('statut'));
    }

    if ($request->filled('type')) {
        $q->where('type', $request->input('type'));
    }

    if ($request->filled('from')) {
        $q->whereDate('created_at', '>=', $request->input('from'));
    }

    if ($request->filled('to')) {
        $q->whereDate('created_at', '<=', $request->input('to'));
    }

    // Pagination
    $perPage = (int) $request->input('per_page', 20);
    $perPage = max(1, min(100, $perPage)); // limite sécurité

    return response()->json([
        'client' => new ClientResource($client),
        'reservations' => $q->paginate($perPage),
    ]);
}

    public function importExcel(ImportClientsExcelRequest $request)
{
    $file = $request->file('file');

    $import = new ClientsImport();

    Excel::import($import, $file);

    return response()->json([
        'message' => 'Import terminé.',
        'inserted' => $import->inserted,
        'updated' => $import->updated,
        'skipped' => $import->skipped,
        'errors' => array_slice($import->errors, 0, 50), // limiter la taille de réponse
        'errors_count' => count($import->errors),
    ], Response::HTTP_OK);
}


    /**
     * GET /clients/{client}/resume : vue d'ensemble pour la fiche client.
     * Ce qu'il reste à payer (réservations et visas non soldés, même règle que
     * le filtre « Impayées » des listes), son prochain départ, ses visas, son
     * solde d'avoir et ses compteurs, calculés sur TOUT son historique.
     */
    public function resume(Client $client)
    {
        $visaQ = DemandeVisa::query()->where('client_id', $client->id)->where('statut', '!=', DemandeVisa::STATUT_ANNULE);
        $insQ = Inscription::query()->where('client_id', $client->id);

        // Même règle que partout : ce qui est facturé moins ce qui est reçu
        $factures = fn () => FactureFilters::visibles(FactureFilters::client(Facture::query(), (int) $client->id));
        $t = $factures()->whereNotIn('factures.statut', FactureFilters::INACTIVES)
            ->selectRaw('coalesce(sum(montant_total), 0) as du, coalesce(sum(' . FactureFilters::SQL_PAYE . '), 0) as paye, coalesce(sum(' . FactureFilters::SQL_RESTE . '), 0) as reste')->toBase()->first();
        [$du, $encaisse, $reste] = [(float) $t->du, (float) $t->paye, (float) $t->reste];
        $dues = FactureFilters::dues($factures()->select('factures.*')->selectRaw(FactureFilters::SQL_PAYE . ' as paye_calc'))
            ->with(['reservation' => fn ($q) => $q->withTrashed()->select('reservations.*')->selectRaw(ReservationFilters::SQL_DEPART . ' as depart_le'), 'demandeVisa', 'inscription.depart.voyage', 'dossier'])
            ->orderBy('date_facture')->orderBy('id')->get();
        $nbARegler = $dues->count();
        $aRegler = $dues->take(50)->map(function (Facture $f) {
            [$r, $v, $i] = [$f->reservation, $f->demandeVisa, $f->inscription];
            $penalite = $f->nature === Facture::PENALITE ? 'Pénalité' : null;
            if ($f->estGroupe() && ($d = $f->dossier)) {
                return [
                    'kind' => 'dossier', 'id' => $d->id, 'reference' => $d->reference, 'type' => 'dossier', 'libelle' => $d->titre ?: 'Facture du dossier',
                    'date' => null, 'total' => (float) $f->montant_total, 'paye' => (float) $f->paye_calc,
                    'reste' => round((float) $f->montant_total - (float) $f->paye_calc, 2), 'facture_id' => $f->id,
                ];
            }

            return [
                'kind' => $v ? 'visa' : ($i ? 'inscription' : 'reservation'), 'id' => ($r ?? $v ?? $i)?->id, 'reference' => ($r ?? $v ?? $i)?->reference ?? $f->numero,
                'type' => $r?->type ?? ($v ? 'evisa' : 'voyage'), 'libelle' => $penalite ?? ($v ? 'Visa ' . $v->pays_destination : $i?->depart?->voyage?->nom),
                'date' => $r?->depart_le ? (string) $r->depart_le : ($v?->date_voyage ? (string) $v->date_voyage : $i?->depart?->date_depart?->toDateString()),
                'total' => (float) $f->montant_total, 'paye' => (float) $f->paye_calc, 'reste' => round((float) $f->montant_total - (float) $f->paye_calc, 2),
                'facture_id' => $f->id,
            ];
        })->values();

        $resas = $client->reservations();
        $parStatut = (clone $resas)->selectRaw('statut, count(*) as n')->groupBy('statut')->pluck('n', 'statut')->map(fn ($n) => (int) $n);

        $prochain = $client->reservations()
            ->select('reservations.id', 'reservations.reference', 'reservations.type', 'reservations.ville_depart', 'reservations.ville_arrivee')
            ->selectRaw(ReservationFilters::SQL_DEPART . ' as depart_le')
            ->where('reservations.statut', '!=', Reservation::STATUT_ANNULE)
            ->with(['flightDetails:id,reservation_id,ville_depart,ville_arrivee', 'hotelDetails:id,reservation_id,etablissement,ville'])
            ->havingRaw('depart_le >= ?', [now()->toDateString()])
            ->orderBy('depart_le')
            ->first();

        // Un voyage peut partir avant la prochaine réservation
        $voyage = (clone $insQ)->where('statut', Inscription::INSCRIT)->with('depart.voyage')
            ->whereHas('depart', fn ($d) => $d->whereDate('date_depart', '>=', now()->toDateString())->where('statut', '!=', 'annule'))->get()
            ->sortBy(fn ($i) => $i->depart->date_depart)->first();
        $depart = $prochain ? [
            'kind'      => 'reservation',
            'id'        => $prochain->id,
            'reference' => $prochain->reference,
            'type'      => $prochain->type,
            'date'      => (string) $prochain->depart_le,
            'trajet'    => $prochain->flightDetails
                ? trim(($prochain->flightDetails->ville_depart ?? '') . ' - ' . ($prochain->flightDetails->ville_arrivee ?? ''), ' -')
                : ($prochain->hotelDetails ? trim(($prochain->hotelDetails->etablissement ?? '') . ' ' . ($prochain->hotelDetails->ville ?? '')) : trim(($prochain->ville_depart ?? '') . ' - ' . ($prochain->ville_arrivee ?? ''), ' -')),
        ] : null;
        if ($voyage && (! $depart || $voyage->depart->date_depart->toDateString() < substr($depart['date'], 0, 10))) {
            $depart = ['kind' => 'inscription', 'id' => $voyage->id, 'reference' => $voyage->reference, 'type' => 'voyage',
                'date' => $voyage->depart->date_depart->toDateString(), 'trajet' => $voyage->depart->voyage?->nom];
        }

        $visa = (clone $visaQ)->whereDate('date_voyage', '>=', now()->toDateString())->orderBy('date_voyage')->first();
        if ($visa && (! $depart || $visa->date_voyage->toDateString() < substr($depart['date'], 0, 10))) {
            $depart = ['kind' => 'visa', 'id' => $visa->id, 'reference' => $visa->reference, 'type' => 'visa',
                'date' => $visa->date_voyage->toDateString(), 'trajet' => 'Visa ' . $visa->pays_destination];
        }

        $visas = DemandeVisa::where('client_id', $client->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get(['id', 'reference', 'pays_destination', 'type_visa', 'date_voyage', 'statut', 'montant_total', 'created_at']);

        return response()->json([
            'reservations' => [
                'total'      => (int) $parStatut->sum(),
                'par_statut' => $parStatut,
                'derniere'   => optional($client->reservations()->latest('created_at')->value('created_at'))->toIso8601String(),
            ],
            'finances' => [
                'du'       => round($du, 2),
                'encaisse' => round($encaisse, 2),
                'reste'    => round($reste, 2),
            ],
            'a_regler' => ['total' => $nbARegler, 'elements' => $aRegler],
            'prochain_depart' => $depart,
            'visas' => [
                'total'   => DemandeVisa::where('client_id', $client->id)->count(),
                'recents' => $visas,
            ],
            'voyages' => [
                'total'   => (clone $insQ)->count(),
                'recents' => (clone $insQ)->select('inscriptions.*')->selectRaw(Inscription::SQL_PAYE . ' as paye_calc')
                    ->with(['client:id,nom,prenom,telephone,deleted_at', 'depart.voyage', 'lignes'])->orderByDesc('id')->limit(5)->get()
                    ->map(fn (Inscription $i) => InscriptionController::ligne($i)),
            ],
            'solde_avoir' => (float) ClientAvoir::soldeForClient($client->id),
        ]);
    }
}
