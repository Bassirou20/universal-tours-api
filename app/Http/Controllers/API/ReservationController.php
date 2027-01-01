<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreReservationRequest;
use App\Http\Requests\UpdateReservationRequest;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Forfait;
use App\Models\Fournisseur;
use App\Models\Paiement;
use App\Models\Participant;
use App\Models\Reservation;
use App\Models\Produit;
use App\Exports\ReservationsExport;
use App\Services\EncaissementService;
use App\Services\FacturationService;
use App\Support\ReservationFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Str;
use App\Support\NomDocument;
use App\Support\TarifsPassagers;


class ReservationController extends Controller
{
    /**
     * Liste des réservations
     */
    public function index(Request $request)
    {
        $perPage = max(1, min((int) $request->get('per_page', 10), 100));

        $query = Reservation::query()
            ->select('reservations.*')
            ->selectRaw(ReservationFilters::SQL_PAYE . ' as paye_calc')
            ->selectRaw(ReservationFilters::sqlReste() . ' as reste_calc')
            ->selectRaw(ReservationFilters::SQL_DEPART . ' as depart_le')
            ->with([
                'client' => fn ($q) => $q->withTrashed(),
                'produit',
                'forfait',
                'participants',
                'passenger',
                'flightDetails',
                'assuranceDetails',
                'evisaDetails',
                'hotelDetails',
                'carDetails',
                'factures.paiements',
                Reservation::AVEC_CREATEUR,
            ]);

        ReservationFilters::apply($query, $request);

        if ($request->get('tri') === 'depart') {
            ReservationFilters::trierParDepart($query);
        } else {
            $query->orderByDesc('reservations.created_at');
        }

        // Compteurs des puces : mêmes filtres, tous statuts
        $base = ReservationFilters::apply(Reservation::query(), $request, true);
        $counts = (clone $base)->selectRaw('statut, count(*) as n')->groupBy('statut')->pluck('n', 'statut')->map(fn ($n) => (int) $n);
        $impayes = ReservationFilters::impayees(clone $base)
            ->selectRaw('count(*) as n, coalesce(sum(' . ReservationFilters::sqlReste() . '), 0) as reste')
            ->toBase()->first();
        $sans = ReservationFilters::sansFacture(clone $base)->selectRaw('count(*) as n, coalesce(sum(reservations.montant_total), 0) as montant')->toBase()->first();

        return response()->json(array_merge($query->paginate($perPage)->toArray(), [
            'counts'  => array_merge([
                Reservation::STATUT_EN_ATTENTE => 0,
                Reservation::STATUT_CONFIRME   => 0,
                Reservation::STATUT_ANNULE     => 0,
            ], $counts->all()),
            'impayes' => ['nombre' => (int) ($impayes->n ?? 0), 'reste' => round((float) ($impayes->reste ?? 0), 2)],
            'sans_facture' => ['nombre' => (int) ($sans->n ?? 0), 'montant' => round((float) ($sans->montant ?? 0), 2)],
        ]));
    }


    /**
     * Création d'une réservation
     */
 public function store(StoreReservationRequest $request)
{
    $data = $request->validated();

    return DB::transaction(function () use ($data) {

        /* -------------------------------------------------
        | 1) CLIENT (existant ou nouveau)
        |-------------------------------------------------*/
        if (!empty($data['client_id'])) {
            // Le Global Scope (trait BelongsToAgency) garantit qu'on ne peut
            // récupérer qu'un client de l'agence courante → 404 sinon.
            $client = Client::findOrFail($data['client_id']);
        } elseif (!empty($data['client'])) {
            // Email unique dans l'agence : déjà connu, on reprend sa fiche au lieu d'en créer une seconde
            $email = $data['client']['email'] ?? null;
            $client = ($email ? Client::where('email', $email)->first() : null) ?? Client::create($data['client']);
        } else {
            return response()->json([
                'message' => 'Client requis (client_id ou client).',
                'errors' => ['client' => ['Client requis (client_id ou client).']]
            ], 422);
        }

        /* -------------------------------------------------
        | 2) COMMUN
        |-------------------------------------------------*/
        
        $type = $data['type'];
        $reference = $this->makeReservationReference($data, $type);

        // Nombre de bénéficiaires annoncé par le client (hôtel et voiture compris)
        $nombrePersonnes = (int) ($data['nombre_personnes'] ?? 1);

        // montants: on privilégie le total calculé / envoyé
        $montantSousTotal = (float) ($data['montant_sous_total'] ?? $data['montant_total'] ?? 0);
        $montantTaxes     = (float) ($data['montant_taxes'] ?? 0);
        $montantTotal     = (float) ($data['montant_total'] ?? ($montantSousTotal + $montantTaxes));

        $participants = $data['participants'] ?? [];

        // Statut : confirmée par défaut, mais peut être créée comme "devis" (en_attente)
        // si le client envoie as_devis=true (paramètre optionnel ignoré sinon par la validation)
        $asDevis = (bool)($data['as_devis'] ?? request()->boolean('as_devis'));
        $statut = $asDevis ? Reservation::STATUT_EN_ATTENTE : Reservation::STATUT_CONFIRME;

        /* -------------------------------------------------
        | 3) Création selon type
        |-------------------------------------------------*/

        // A) BILLET AVION (1 réservation = 1 passager)
        // A) BILLET AVION (1 réservation = 1 passager)
       if ($type === Reservation::TYPE_BILLET_AVION) {
            // Un tarif par passager : la vente est leur somme
            if ($totaux = TarifsPassagers::totaux($data, true)) {
                [$montantSousTotal, $montantTaxes, $montantTotal] = array_values($totaux);
            }

            $reservation = Reservation::create([
                'client_id' => $client->id,
                'type' => Reservation::TYPE_BILLET_AVION,
                'reference' => $reference,
                'statut' => $statut,
                'nombre_personnes' => $nombrePersonnes,
                'montant_sous_total' => $montantSousTotal,
                'montant_taxes' => $montantTaxes,
                'montant_total' => $montantTotal,
                ...Fournisseur::pourVente($data, Reservation::TYPE_BILLET_AVION),
                'notes' => $data['notes'] ?? null,
            ]);

            $createdPassengers = collect();

            $passengerIsClient = array_key_exists('passenger_is_client', $data)
                ? (bool) $data['passenger_is_client']
                : true;

            $singlePassenger = !empty($data['passenger']) && is_array($data['passenger'])
                ? $data['passenger']
                : null;

            $multiplePassengers = collect($data['passengers'] ?? [])
                ->filter(fn ($p) => !empty(trim((string)($p['nom'] ?? ''))))
                ->values();

            // 1) Si le payeur fait partie des voyageurs
            if ($passengerIsClient) {
                $createdPassengers->push(
                    $reservation->participants()->create([
                        'nom' => $client->nom,
                        'prenom' => $client->prenom,
                        'role' => 'passenger',
                        'pnr' => self::pnrPropre($data['client_pnr'] ?? null),
                        ...TarifsPassagers::colonnes($data['client_prix_achat'] ?? null, $data['client_frais'] ?? null),
                    ])
                );
            }

            // 2) Cas billet simple
            if ($singlePassenger) {
                $createdPassengers->push(
                    $reservation->participants()->create([
                        'nom' => $singlePassenger['nom'],
                        'prenom' => $singlePassenger['prenom'] ?? null,
                        'passport' => $singlePassenger['passport'] ?? null,
                        'sexe' => $singlePassenger['sexe'] ?? null,
                        'role' => 'passenger',
                    ])
                );
            }

            // 3) Cas billets multiples
            foreach ($multiplePassengers as $p) {
                $createdPassengers->push(
                    $reservation->participants()->create([
                        'nom' => $p['nom'],
                        'prenom' => $p['prenom'] ?? null,
                        'passport' => $p['passport'] ?? null,
                        'sexe' => $p['sexe'] ?? null,
                        'role' => 'passenger',
                        'pnr' => self::pnrPropre($p['pnr'] ?? null),
                        ...TarifsPassagers::colonnes($p['prix_achat'] ?? null, $p['frais'] ?? null),
                    ])
                );
            }

            // 4) Fallback de sécurité
            if ($createdPassengers->isEmpty()) {
                $createdPassengers->push(
                    $reservation->participants()->create([
                        'nom' => $client->nom,
                        'prenom' => $client->prenom,
                        'role' => 'passenger',
                    ])
                );
            }

            // 5) Le premier passenger devient le passenger principal
            $reservation->update([
                'passenger_id' => $createdPassengers->first()->id,
                'nombre_personnes' => $createdPassengers->count(),
            ]);

            // 6) Flight details
            if (!empty($data['flight_details']) && is_array($data['flight_details'])) {
                $hasAny = collect($data['flight_details'])->filter(function ($v) {
                    return !is_null($v) && trim((string) $v) !== '';
                })->isNotEmpty();

                if ($hasAny) {
                    $res = collect($data['flight_details'])->only([
                        'ville_depart',
                        'ville_arrivee',
                        'date_depart',
                        'date_arrivee',
                        'compagnie',
                        'pnr',
                        'classe'
                    ])->toArray();

                    $reservation->flightDetails()->create($res);
                }
            }
            // Le PNR du vol reprend ceux des passagers
            self::resumerPnr($reservation, false);

            // Un devis a sa facture en brouillon (hors du reste à encaisser), émise à la confirmation
            FacturationService::garantir($reservation, ! $asDevis);

            return response()->json(
                $reservation->load([
                    'client',
                    'participants',
                    'passenger',
                    'flightDetails',
                    'factures.paiements'
                ]),
                Response::HTTP_CREATED
            );
        }
                if ($type === Reservation::TYPE_ASSURANCE) {

            $reservation = Reservation::create([
                'client_id' => $client->id,
                'type' => Reservation::TYPE_ASSURANCE,
                'reference' => $reference,
                'statut' => $statut,
                'nombre_personnes' => $nombrePersonnes,

                // comme billet : montants détaillés
                'montant_sous_total' => $montantSousTotal,
                'montant_taxes' => $montantTaxes,
                'montant_total' => $montantTotal,
                ...Fournisseur::pourVente($data, Reservation::TYPE_ASSURANCE),

                'notes' => $data['notes'] ?? null,
            ]);

            // Déterminer le bénéficiaire (même logique que billet)
            $passengerIsClient = array_key_exists('passenger_is_client', $data)
                ? (bool) $data['passenger_is_client']
                : true;

            if ($passengerIsClient) {
                $beneficiary = $reservation->participants()->create([
                    'nom' => $client->nom,
                    'prenom' => $client->prenom,
                    'role' => 'beneficiary',
                ]);
            } else {
                // si passenger fourni -> on le crée
                if (!empty($data['passenger']) && !empty($data['passenger']['nom'])) {
                    $beneficiary = $reservation->participants()->create([
                        'nom' => $data['passenger']['nom'],
                        'prenom' => $data['passenger']['prenom'] ?? null,
                        'passport' => $data['passenger']['passport'] ?? null,
                        'sexe' => $data['passenger']['sexe'] ?? null,
                        'role' => 'beneficiary',
                    ]);
                } else {
                    // fallback : client
                    $beneficiary = $reservation->participants()->create([
                        'nom' => $client->nom,
                        'prenom' => $client->prenom,
                        'role' => 'beneficiary',
                    ]);
                }
            }

            // Lier beneficiary à passenger_id (comme billet)
            $reservation->update(['passenger_id' => $beneficiary->id]);

            // details assurance (libellé + dates)
            $reservation->assuranceDetails()->create([
                'libelle' => $data['assurance_details']['libelle'],
                'date_debut' => $data['assurance_details']['date_debut'],
                'date_fin' => $data['assurance_details']['date_fin'] ?? null,
            ]);

            // Un devis a sa facture en brouillon (hors du reste à encaisser), émise à la confirmation
            FacturationService::garantir($reservation, ! $asDevis);

            return response()->json(
                $reservation->load([
                    'client',
                    'passenger',         // important (bénéficiaire)
                    'participants',      // optionnel, utile au débogage
                    'assuranceDetails',
                    'factures.paiements',
                ]),
                Response::HTTP_CREATED
            );
        }


        // B) EVISA
        if ($type === Reservation::TYPE_EVISA) {

            $reservation = Reservation::create([
                'client_id'          => $client->id,
                'type'               => Reservation::TYPE_EVISA,
                'reference'          => $reference,
                'statut'             => $statut,
                'nombre_personnes'   => $nombrePersonnes,
                'montant_sous_total' => $montantSousTotal,
                'montant_taxes'      => $montantTaxes,
                'montant_total'      => $montantTotal,
                'notes'              => $data['notes'] ?? null,
            ]);

            // Demandeurs : même logique que billet avion (passenger_is_client + passengers[])
            $createdDemandeurs = collect();

            $passengerIsClient = array_key_exists('passenger_is_client', $data)
                ? (bool) $data['passenger_is_client']
                : true;

            $multiplePassengers = collect($data['passengers'] ?? [])
                ->filter(fn ($p) => !empty(trim((string)($p['nom'] ?? ''))))
                ->values();

            if ($passengerIsClient) {
                $createdDemandeurs->push(
                    $reservation->participants()->create([
                        'nom'    => $client->nom,
                        'prenom' => $client->prenom,
                        'role'   => 'demandeur',
                    ])
                );
            }

            foreach ($multiplePassengers as $p) {
                $createdDemandeurs->push(
                    $reservation->participants()->create([
                        'nom'      => $p['nom'],
                        'prenom'   => $p['prenom'] ?? null,
                        'passport' => $p['passport'] ?? null,
                        'role'     => 'demandeur',
                    ])
                );
            }

            if ($createdDemandeurs->isEmpty()) {
                $createdDemandeurs->push(
                    $reservation->participants()->create([
                        'nom'    => $client->nom,
                        'prenom' => $client->prenom,
                        'role'   => 'demandeur',
                    ])
                );
            }

            $reservation->update([
                'passenger_id'     => $createdDemandeurs->first()->id,
                'nombre_personnes' => $createdDemandeurs->count(),
            ]);

            // Détails e-visa
            if (!empty($data['evisa_details']) && is_array($data['evisa_details'])) {
                $ed = $data['evisa_details'];
                $reservation->evisaDetails()->create([
                    'pays_destination' => $ed['pays_destination'],
                    'type_visa'        => $ed['type_visa'] ?? null,
                    'date_voyage'      => $ed['date_voyage'] ?? null,
                    'duree_sejour'     => $ed['duree_sejour'] ?? null,
                ]);
            }

            // Un devis a sa facture en brouillon (hors du reste à encaisser), émise à la confirmation
            FacturationService::garantir($reservation, ! $asDevis);

            return response()->json(
                $reservation->load([
                    'client',
                    'participants',
                    'passenger',
                    'evisaDetails',
                    'hotelDetails',
                    'carDetails',
                    'factures.paiements',
                ]),
                Response::HTTP_CREATED
            );
        }

        // C) FORFAIT
        if ($type === Reservation::TYPE_FORFAIT) {

            $forfait = Forfait::findOrFail($data['forfait_id']);

            $reservation = Reservation::create([
                'client_id' => $client->id,
                'type' => Reservation::TYPE_FORFAIT,

                'produit_id' => null,
                'forfait_id' => $forfait->id,

                'reference' => $reference,
                'statut' => $statut,

                'nombre_personnes' => $nombrePersonnes,
                'montant_sous_total' => $montantSousTotal,
                'montant_taxes' => $montantTaxes,
                'montant_total' => $montantTotal,

                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($participants as $p) {
                $reservation->participants()->create($p);
            }

            // Facture auto (1 seule fois)
            // Un devis a sa facture en brouillon (hors du reste à encaisser), émise à la confirmation
            FacturationService::garantir($reservation, ! $asDevis);

            return response()->json(
                $reservation->load(['client', 'forfait', 'participants', 'factures.paiements']),
                Response::HTTP_CREATED
            );
        }

        

        // C) AUTRES TYPES (hotel/voiture/evenement)
        $produit = $this->resolveProduit($type, $data);

        if ($produit->type !== $type) {
            return response()->json([
                'message' => "Le produit sélectionné ne correspond pas au type de réservation ({$type}).",
                'errors' => ['produit_id' => ["Le produit sélectionné ne correspond pas au type de réservation ({$type})."]]
            ], 422);
        }

        $reservation = Reservation::create([
            'client_id' => $client->id,
            'type' => $type,
            'produit_id' => $produit->id,
            'forfait_id' => $data['forfait_id'] ?? null,

            'reference' => $reference,
            'statut' => $statut,

            'nombre_personnes' => $nombrePersonnes,
            'montant_sous_total' => $montantSousTotal,
            'montant_taxes' => $montantTaxes,
            'montant_total' => $montantTotal,

            'notes' => $data['notes'] ?? null,
            // Hôtel, voiture : le fournisseur (hôtel, loueur, réceptif), comme pour les billets
            ...(in_array($type, [Reservation::TYPE_HOTEL, Reservation::TYPE_VOITURE], true) ? Fournisseur::pourVente($data, $type) : []),
        ]);

        // Participants seulement si evenement (selon ta règle)
        if ($type === Reservation::TYPE_EVENEMENT) {
            foreach ($participants as $p) {
                $reservation->participants()->create($p);
            }
        }

        // Hôtel / voiture : détails de la prestation + noms des bénéficiaires (facultatifs)
        if (in_array($type, [Reservation::TYPE_HOTEL, Reservation::TYPE_VOITURE], true)) {
            $this->saveSejourDetails($reservation, $type, $data);

            foreach ($participants as $p) {
                $reservation->participants()->create([
                    'nom'    => $p['nom'],
                    'prenom' => $p['prenom'] ?? null,
                    'role'   => 'occupant',
                ]);
            }
        }

        // Facture auto (1 seule fois)
        // Un devis a sa facture en brouillon (hors du reste à encaisser), émise à la confirmation
            FacturationService::garantir($reservation, ! $asDevis);

        // Note : la notification "reservation_created" est gérée par ReservationObserver

        return response()->json(
            $reservation->load(['client', 'produit', 'forfait', 'participants', 'hotelDetails', 'carDetails', 'factures.paiements']),
            Response::HTTP_CREATED
        );
    });
}




    /**
     * Détails d'une réservation
     */
   public function show($id)
{
    $reservation = Reservation::with([
        'client' => fn ($q) => $q->withTrashed(),
        'produit',
        'forfait',
        'participants',
        'passenger',
        'flightDetails',
        'assuranceDetails',
        'evisaDetails',
        'hotelDetails',
        'carDetails',
        'factures.paiements',
        'penalites.imposedBy:id,prenom,nom',
        'penalites.avoir',
        'penalites.facture',
        'dossier:id,reference,titre',
        Reservation::AVEC_CREATEUR,
    ])->findOrFail($id);

    return response()->json($reservation);
}



    /**
     * Mise à jour d'une réservation
     */

    /**
     * GET /reservations/fournisseurs?vente=billet_avion : les fournisseurs enregistrés de l'agence,
     * pour la liste « Fournisseur » d'une vente. Seulement ceux du type qui sert cette vente
     * (billets pour un billet, visas pour une demande de visa), plus ceux dont le type n'est pas
     * encore précisé. Ouvert à tous les membres : la page Fournisseurs reste aux responsables.
     */
    public function fournisseurs(Request $request)
    {
        $type = Fournisseur::typePourVente($request->query('vente'));
        $inclure = (int) $request->query('inclure'); // celui de la vente modifiée, même d'un autre type
        $liste = Fournisseur::query()
            ->when($type, fn ($q) => $q->where(fn ($w) => $w->where('type', $type)->orWhereNull('type')
                ->when($inclure > 0, fn ($w) => $w->orWhere('id', $inclure))))
            ->get(['id', 'nom', 'type', 'description'])
            // La note (ville, contact) sert à retrouver un hôtel par sa ville
            ->map(fn (Fournisseur $f) => ['id' => $f->id, 'nom' => trim((string) $f->nom), 'type' => $f->type, 'note' => Fournisseur::nomPropre($f->description) ?: null])
            ->filter(fn ($f) => $f['nom'] !== '')
            // Ordre alphabétique sans tenir compte des accents ni de la casse (« Sénégal » avant « Sunu »)
            ->sortBy(fn ($f) => mb_strtolower(\Illuminate\Support\Str::ascii($f['nom'])))
            ->values();

        return response()->json(['data' => $liste]);
    }

    /**
     * PATCH /reservations/fournisseurs/{id} : modifier un fournisseur (nom, type) depuis une vente,
     * sans passer par la page Fournisseurs. Responsables seulement. Deux fournisseurs de l'agence
     * ne portent pas le même nom ; un nouveau nom suit dans ses ventes et ses dépenses.
     */
    public function modifierFournisseur(Request $request, Fournisseur $fournisseur)
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:150'],
            'type' => ['nullable', Rule::in(array_keys(Fournisseur::TYPES))],
        ], ['nom.required' => 'Le nom est requis.', 'type.in' => "Ce type n'existe pas."]);
        $nom = trim((string) preg_replace('/\s+/u', ' ', $data['nom']));
        if ($nom === '') {
            throw ValidationException::withMessages(['nom' => 'Le nom est requis.']);
        }
        $doublon = Fournisseur::query()->whereKeyNot($fournisseur->id)->whereRaw('LOWER(TRIM(nom)) = ?', [mb_strtolower($nom)])->exists();
        if ($doublon) {
            throw ValidationException::withMessages(['nom' => 'Un autre fournisseur porte déjà ce nom.']);
        }
        $fournisseur->update(['nom' => $nom, 'type' => $data['type'] ?? null]);

        return response()->json(['data' => ['id' => $fournisseur->id, 'nom' => $fournisseur->nom, 'type' => $fournisseur->type]]);
    }

   /** Tout ou rien : un refus (prix sous le déjà payé, par exemple) ne laisse rien d'écrit. */

   public function update(UpdateReservationRequest $request, Reservation $reservation)
{
    return DB::transaction(fn () => $this->appliquerMiseAJour($request, $reservation));
}

   private function appliquerMiseAJour(UpdateReservationRequest $request, Reservation $reservation)
{
    $data = $request->validated();

    // cohérence type/produit si modifié
    if (!empty($data['produit_id'])) {
        $produit = Produit::findOrFail($data['produit_id']);
        $finalType = $data['type'] ?? $reservation->type;

        if ($produit->type !== $finalType) {
            return response()->json([
                'message' => "Le produit sélectionné ne correspond pas au type de réservation ({$finalType})."
            ], 422);
        }
    }

    $finalType = $data['type'] ?? $reservation->type;
    // PNR du vol encore envoyé (anciens écrans) : sinon, il suit ceux des passagers
    $pnrDuVolEnvoye = array_key_exists('pnr', $data);

    // MAJ billet avion: flight details optionnels (on ne touche que si au moins 1 champ vol est envoyé)
    if ($finalType === Reservation::TYPE_BILLET_AVION) {
        $flightKeys = ['ville_depart', 'ville_arrivee', 'date_depart', 'date_arrivee', 'compagnie', 'pnr', 'classe'];

        $anyFlightFieldSent = false;
        foreach ($flightKeys as $k) {
            if (array_key_exists($k, $data)) {
                $anyFlightFieldSent = true;
                break;
            }
        }

        if ($anyFlightFieldSent) {
            $existing = $reservation->flightDetails;

            $payload = [
                'ville_depart'  => array_key_exists('ville_depart', $data)  ? ($data['ville_depart'] ?: null)  : ($existing->ville_depart ?? null),
                'ville_arrivee' => array_key_exists('ville_arrivee', $data) ? ($data['ville_arrivee'] ?: null) : ($existing->ville_arrivee ?? null),
                'date_depart'   => array_key_exists('date_depart', $data)   ? ($data['date_depart'] ?: null)   : ($existing->date_depart ?? null),
                'date_arrivee'  => array_key_exists('date_arrivee', $data)  ? ($data['date_arrivee'] ?: null)  : ($existing->date_arrivee ?? null),
                'compagnie'     => array_key_exists('compagnie', $data)     ? ($data['compagnie'] ?: null)     : ($existing->compagnie ?? null),
                'pnr'           => array_key_exists('pnr', $data)           ? ($data['pnr'] ?: null)           : ($existing->pnr ?? null),
                'classe'        => array_key_exists('classe', $data)        ? ($data['classe'] ?: null)        : ($existing->classe ?? null),
            ];

            $reservation->flightDetails()->updateOrCreate(
                ['reservation_id' => $reservation->id],
                $payload
            );
        }

        // On ne stocke pas ces champs sur reservations table si tu utilises la table reservation_flight_details
        foreach (['ville_depart','ville_arrivee','date_depart','date_arrivee','compagnie','pnr','classe'] as $k) {
            unset($data[$k]);
        }
    }

    // MAJ assurance details : optionnels en update (on ne touche que si assurance_details est envoyé)
    if ($finalType === Reservation::TYPE_ASSURANCE) {
        if (array_key_exists('assurance_details', $data) && is_array($data['assurance_details'])) {
            $incoming = $data['assurance_details'];
            $existing = $reservation->assuranceDetails;

            // Si le front envoie un objet vide {}, on ignore (pas de MAJ)
            $hasAny = false;
            foreach (['libelle','date_debut','date_fin'] as $k) {
                if (array_key_exists($k, $incoming)) { $hasAny = true; break; }
            }

            if ($hasAny) {
                $reservation->assuranceDetails()->updateOrCreate(
                    ['reservation_id' => $reservation->id],
                    [
                        'libelle' => array_key_exists('libelle', $incoming)
                            ? ($incoming['libelle'] ?: '')
                            : ($existing->libelle ?? ''),

                        'date_debut' => array_key_exists('date_debut', $incoming)
                            ? ($incoming['date_debut'] ?: null)
                            : ($existing->date_debut ?? null),

                        'date_fin' => array_key_exists('date_fin', $incoming)
                            ? ($incoming['date_fin'] ?: null)
                            : ($existing->date_fin ?? null),
                    ]
                );
            }
        }

        unset($data['assurance_details']);
    }

    // MAJ e-visa details
    if ($finalType === Reservation::TYPE_EVISA) {
        if (array_key_exists('evisa_details', $data) && is_array($data['evisa_details'])) {
            $incoming = $data['evisa_details'];
            $existing = $reservation->evisaDetails;

            $hasAny = false;
            foreach (['pays_destination', 'type_visa', 'date_voyage', 'duree_sejour'] as $k) {
                if (array_key_exists($k, $incoming)) { $hasAny = true; break; }
            }

            if ($hasAny) {
                $reservation->evisaDetails()->updateOrCreate(
                    ['reservation_id' => $reservation->id],
                    [
                        'pays_destination' => array_key_exists('pays_destination', $incoming)
                            ? ($incoming['pays_destination'] ?: '')
                            : ($existing->pays_destination ?? ''),

                        'type_visa' => array_key_exists('type_visa', $incoming)
                            ? ($incoming['type_visa'] ?: null)
                            : ($existing->type_visa ?? null),

                        'date_voyage' => array_key_exists('date_voyage', $incoming)
                            ? ($incoming['date_voyage'] ?: null)
                            : ($existing->date_voyage ?? null),

                        'duree_sejour' => array_key_exists('duree_sejour', $incoming)
                            ? ($incoming['duree_sejour'] ?: null)
                            : ($existing->duree_sejour ?? null),
                    ]
                );
            }
        }

        unset($data['evisa_details']);
    }

    // MAJ détails hôtel / voiture (uniquement si le front les envoie)
    if (in_array($finalType, [Reservation::TYPE_HOTEL, Reservation::TYPE_VOITURE], true)) {
        $this->saveSejourDetails($reservation, $finalType, $data);
    }
    unset($data['hotel_details'], $data['car_details']);

    // Sync participants si le front les envoie (FORFAIT / EVENEMENT / HOTEL / VOITURE)
    if (array_key_exists('participants', $data)) {

        // billet_avion / assurance / evisa => gérés plus bas (passager / bénéficiaire)
        if (!in_array($finalType, [
            Reservation::TYPE_FORFAIT,
            Reservation::TYPE_EVENEMENT,
            Reservation::TYPE_HOTEL,
            Reservation::TYPE_VOITURE,
        ], true)) {
            // soit ignore :
            unset($data['participants']);
        } else {
            $incoming = is_array($data['participants']) ? $data['participants'] : [];

            // On supprime les anciens "participants" (hors passenger/beneficiary si tu veux)
            $reservation->participants()
                ->where('role', '!=', 'passenger')   // adapte selon ta logique
                ->where('role', '!=', 'beneficiary') // assurance
                ->delete();

            // On recrée
            foreach ($incoming as $p) {
                $reservation->participants()->create([
                    'nom' => $p['nom'],
                    'prenom' => $p['prenom'] ?? null,
                    'age' => $p['age'] ?? null,
                    'passport' => $p['passport'] ?? null, // si colonne existe
                    'remarques' => $p['remarques'] ?? null, // si colonne existe
                    'role' => $p['role'] ?? (in_array($finalType, [Reservation::TYPE_HOTEL, Reservation::TYPE_VOITURE], true) ? 'occupant' : 'participant'),
                ]);
            }

            // Important : on ne veut pas que reservation->update() tente d’update "participants"
            unset($data['participants']);
        }
    }

// MAJ bénéficiaire / passager (billet_avion + assurance)
if (in_array($finalType, [Reservation::TYPE_BILLET_AVION, Reservation::TYPE_ASSURANCE, Reservation::TYPE_EVISA], true)) {

    $reservation->loadMissing('client', 'participants', 'passenger');

    $role = match ($finalType) {
        Reservation::TYPE_ASSURANCE => 'beneficiary',
        Reservation::TYPE_EVISA     => 'demandeur',
        default                     => 'passenger',
    };

    $wantsPassengerUpdate =
        array_key_exists('passenger_id', $data) ||
        array_key_exists('passenger_is_client', $data) ||
        array_key_exists('passenger', $data);

    if ($wantsPassengerUpdate) {

        // 1) Si on force un passenger_id (participant existant de la réservation)
        if (!empty($data['passenger_id'])) {
            $p = $reservation->participants()
                ->whereKey($data['passenger_id'])
                ->firstOrFail();

            // on s'assure du role
            $p->update(['role' => $role]);

            $reservation->passenger_id = $p->id;
            $reservation->save();
        } else {

            // 2) Sinon, passenger_is_client = true => client = passager
            $isClientPassenger = array_key_exists('passenger_is_client', $data)
                ? (bool) $data['passenger_is_client']
                : false;

            if ($isClientPassenger) {

                // on réutilise si possible un participant existant (role passager/bénéficiaire)
                $p = $reservation->participants()
                    ->where('role', $role)
                    ->first();

                if (!$p) {
                    $p = $reservation->participants()->create([
                        'nom' => $reservation->client->nom,
                        'prenom' => $reservation->client->prenom,
                        'role' => $role,
                    ]);
                } else {
                    // optionnel : garder synchro avec le client
                    $p->update([
                        'nom' => $reservation->client->nom,
                        'prenom' => $reservation->client->prenom,
                        'role' => $role,
                    ]);
                }

                $reservation->passenger_id = $p->id;
                $reservation->save();

            } else {

                // 3) passenger = {...} => autre personne
                if (!empty($data['passenger']) && is_array($data['passenger'])) {

                    $incoming = $data['passenger'];

                    // si un passenger existe déjà sur cette réservation, on le met à jour
                    $p = $reservation->passenger;
                    $canUpdateExisting =
                        $p &&
                        (int) $p->reservation_id === (int) $reservation->id;

                    if ($canUpdateExisting) {
                        $p->update([
                            'nom' => $incoming['nom'] ?? $p->nom,
                            'prenom' => $incoming['prenom'] ?? $p->prenom,
                            'role' => $role,
                        ]);
                    } else {
                        $p = $reservation->participants()->create([
                            'nom' => $incoming['nom'],
                            'prenom' => $incoming['prenom'] ?? null,
                            'role' => $role,
                        ]);
                    }

                    $reservation->passenger_id = $p->id;
                    $reservation->save();
                }
            }
        }
    }

    // IMPORTANT : éviter que reservation->update() tente de gérer ces champs
    unset($data['passenger_id'], $data['passenger_is_client'], $data['passenger']);
}

// MAJ multi-passagers (billet_avion)
if (in_array($finalType, [Reservation::TYPE_BILLET_AVION, Reservation::TYPE_EVISA], true) && array_key_exists('passengers', $data)) {

    $incoming = is_array($data['passengers']) ? $data['passengers'] : [];

    // supprime les anciens passagers
    $reservation->participants()->where('role', 'passenger')->delete();

    $created = [];
    foreach ($incoming as $p) {
        if (empty($p['nom'])) continue;

        $created[] = $reservation->participants()->create([
            'nom' => $p['nom'],
            'prenom' => $p['prenom'] ?? null,
            'passport' => $p['passport'] ?? null,
            'sexe' => $p['sexe'] ?? null,
            'role' => 'passenger',
            'pnr' => self::pnrPropre($p['pnr'] ?? null),
            ...TarifsPassagers::colonnes($p['prix_achat'] ?? null, $p['frais'] ?? null),
        ]);
    }
    // Un tarif par passager : la vente est leur somme
    if ($finalType === Reservation::TYPE_BILLET_AVION && ($totaux = TarifsPassagers::totaux($data, false))) {
        $data = array_merge($data, $totaux);
    }
    if ($finalType === Reservation::TYPE_BILLET_AVION) {
        self::resumerPnr($reservation, ! $pnrDuVolEnvoye);
    }

    // met à jour passenger_id (principal) + nombre_personnes
    $reservation->passenger_id = !empty($created) ? $created[0]->id : null;
    $reservation->nombre_personnes = max(1, count($created));
    $reservation->save();

    // ne pas laisser reservation->update() tenter de sauver passengers
    unset($data['passengers']);

    // Si on a envoyé passengers[], on ignore l’ancienne logique passenger/passenger_id
    unset($data['passenger_id'], $data['passenger_is_client'], $data['passenger']);
}

    if (array_key_exists('fournisseur_id', $data) || array_key_exists('fournisseur_nom', $data)) {
        $data = array_merge($data, Fournisseur::pourVente($data, $reservation->type));
    }

    // Update reservation (champs communs / produit / forfait / montants etc.)
    $reservation->update($data);

    if (($reservation->fresh()->statut ?? null) === Reservation::STATUT_CONFIRME) {
        $this->ensureFactureEmise($reservation->fresh());
    }

    return $reservation->fresh()->load([
        'client',
        'produit',
        'forfait',
        'participants',
        'passenger',
        'flightDetails',
        'assuranceDetails',
        'evisaDetails',
        'hotelDetails',
        'carDetails',
        'factures.paiements'
    ]);
}
    private static function pnrPropre(?string $pnr): ?string
    {
        $pnr = mb_strtoupper(trim((string) $pnr));

        return $pnr !== '' ? mb_substr($pnr, 0, 50) : null;
    }

    /**
     * Chaque passager a son PNR ; celui du vol les résume (un seul quand tous voyagent sous le
     * même), pour la recherche, l'état des ventes et les exports. Sans PNR de passager, le PNR
     * du vol reste celui saisi, sauf s'il faut l'effacer (passagers modifiés sans aucun PNR).
     */
    private static function resumerPnr(Reservation $reservation, bool $effacerSiAucun): void
    {
        $pnrs = $reservation->participants()->where('role', 'passenger')->pluck('pnr')
            ->map(fn ($p) => self::pnrPropre($p))->filter()->unique()->values();
        if ($pnrs->isEmpty() && ! ($effacerSiAucun && $reservation->flightDetails()->exists())) {
            return;
        }
        $reservation->flightDetails()->updateOrCreate(['reservation_id' => $reservation->id],
            ['pnr' => $pnrs->isEmpty() ? null : mb_substr($pnrs->implode(', '), 0, 255)]);
    }

    /**
     * Service vendu pour une réservation hôtel / voiture / évènement.
     *
     * - produit_id fourni → on l'utilise tel quel ;
     * - sinon (hôtel / voiture) → le nom saisi librement dans les détails sert à
     *   retrouver le service du catalogue de l'agence, ou à le créer. Le
     *   catalogue se remplit ainsi tout seul, sans saisie préalable.
     */
    private function resolveProduit(string $type, array $data): Produit
    {
        if (!empty($data['produit_id'])) {
            return Produit::findOrFail($data['produit_id']);
        }

        $nom = trim((string) match ($type) {
            Reservation::TYPE_HOTEL   => $data['hotel_details']['etablissement'] ?? '',
            Reservation::TYPE_VOITURE => $data['car_details']['vehicule'] ?? '',
            default                   => '',
        });

        abort_if($nom === '', 422, 'Le produit est obligatoire pour ce type de réservation.');

        // Le Global Scope AgencyScope limite déjà la recherche à l'agence courante,
        // et BelongsToAgency renseigne agency_id à la création.
        return Produit::firstOrCreate(
            ['type' => $type, 'nom' => $nom],
            ['prix_base' => 0, 'actif' => true]
        );
    }

    /**
     * Enregistre (création ou mise à jour) les détails hôtel / voiture envoyés
     * par le front. Ne fait rien si le bloc de détails est absent.
     */
    private function saveSejourDetails(Reservation $reservation, string $type, array $data): void
    {
        if ($type === Reservation::TYPE_HOTEL && !empty($data['hotel_details']) && is_array($data['hotel_details'])) {
            $d = $data['hotel_details'];
            $reservation->hotelDetails()->updateOrCreate(
                ['reservation_id' => $reservation->id],
                [
                    'etablissement'       => ($d['etablissement'] ?? null) ?: $reservation->produit?->nom,
                    'ville'               => ($d['ville'] ?? null) ?: null,
                    'date_arrivee'        => $d['date_arrivee'],
                    'date_depart'         => $d['date_depart'],
                    'nb_chambres'         => (int) ($d['nb_chambres'] ?? 1) ?: 1,
                    'type_chambre'        => ($d['type_chambre'] ?? null) ?: null,
                    'pension'             => ($d['pension'] ?? null) ?: null,
                    'numero_confirmation' => ($d['numero_confirmation'] ?? null) ?: null,
                ]
            );
        }

        if ($type === Reservation::TYPE_VOITURE && !empty($data['car_details']) && is_array($data['car_details'])) {
            $d = $data['car_details'];
            $reservation->carDetails()->updateOrCreate(
                ['reservation_id' => $reservation->id],
                [
                    'vehicule'            => ($d['vehicule'] ?? null) ?: $reservation->produit?->nom,
                    'date_prise'          => $d['date_prise'],
                    'date_restitution'    => $d['date_restitution'],
                    'lieu_prise'          => ($d['lieu_prise'] ?? null) ?: null,
                    'lieu_restitution'    => ($d['lieu_restitution'] ?? null) ?: null,
                    'nb_vehicules'        => (int) ($d['nb_vehicules'] ?? 1) ?: 1,
                    'avec_chauffeur'      => (bool) ($d['avec_chauffeur'] ?? false),
                    'numero_confirmation' => ($d['numero_confirmation'] ?? null) ?: null,
                ]
            );
        }
    }

    /**
     * Suppression d'une réservation
     */
    public function destroy(Reservation $reservation)
    {
        abort_unless(in_array(auth()->user()?->role, ['owner', 'admin', 'super_admin'], true), 403, 'Seul un responsable peut supprimer une réservation.');
        DB::transaction(function () use ($reservation) {
            FacturationService::avantSuppression($reservation);
            $reservation->delete();
        });

        return response()->noContent();
    }


    public function confirmer(Reservation $reservation)
{
    if ($reservation->statut === Reservation::STATUT_ANNULE) {
        return response()->json([
            'message' => "Impossible de confirmer une réservation annulée.",
            'errors' => ['statut' => ["Réservation annulée."]]
        ], 422);
    }

    return DB::transaction(function () use ($reservation) {

        // 1) confirmer réservation
        $reservation->update(['statut' => Reservation::STATUT_CONFIRME]);

        // 2) garantir facture émise
        $facture = $this->ensureFactureEmise($reservation);

        // Note : la notification "reservation_confirmed" est gérée par ReservationObserver (détecte changement de statut)

        return response()->json([
            'reservation' => $reservation->fresh()->load(['client','produit','forfait','participants','factures.paiements']),
            'facture' => $facture->fresh()->load(['paiements']),
        ], Response::HTTP_OK);
    });
}

public function makeReservationReference(array $data, string $type): string
{
    // 1) Si une référence est fournie (import Excel), on la respecte
    $incoming = trim((string)($data['reference'] ?? ''));
    if ($incoming !== '') {
        return $this->ensureUniqueReference($incoming);
    }

    // 2) Billet avion : priorité au PNR s'il existe
    if ($type === \App\Models\Reservation::TYPE_BILLET_AVION) {
        $pnr = trim((string)($data['flight_details']['pnr'] ?? ''));
        if ($pnr !== '') {
            return $this->ensureUniqueReference(Str::upper($pnr));
        }
    }

    // 3) Génération format multi-tenant : {AGENCY_PREFIX}-{TYPE}-{YYMMDD}-{NNN}
    //    Ex: UTA-HOT-260527-001 pour Universal Tours, SHV-HOT-260527-001 pour Sahara
    //    NNN = séquence quotidienne par type ET par agence (chaque agence a sa propre série).
    $typeCode = match ($type) {
        \App\Models\Reservation::TYPE_BILLET_AVION => 'AV',
        \App\Models\Reservation::TYPE_HOTEL        => 'HOT',
        \App\Models\Reservation::TYPE_VOITURE      => 'CAR',
        \App\Models\Reservation::TYPE_EVENEMENT    => 'EVT',
        \App\Models\Reservation::TYPE_FORFAIT      => 'PKG',
        \App\Models\Reservation::TYPE_ASSURANCE    => 'ASS',
        \App\Models\Reservation::TYPE_EVISA        => 'EVS',
        default                                    => 'RES',
    };

    // Préfixe agence : récupéré depuis l'agence courante (ex: UTA, SHV).
    // Fallback "UT" pour les exécutions hors contexte tenant (CLI, super_admin).
    $agency       = current_agency();
    $agencyPrefix = $agency?->ref_prefix ?? 'UT';

    $dateShort = now()->format('ymd'); // YYMMDD
    $prefix    = "{$agencyPrefix}-{$typeCode}-{$dateShort}-";

    // Détermine la prochaine séquence du jour pour ce type DANS CETTE AGENCE.
    // Le Global Scope ajoute déjà WHERE agency_id = X, donc la séquence
    // est naturellement isolée par agence (pas de fuite cross-agence).
    $lastRef = \App\Models\Reservation::query()
        ->where('reference', 'like', $prefix . '%')
        ->orderByDesc('reference')
        ->value('reference');

    $next = 1;
    if ($lastRef && preg_match('/-(\d{3,})$/', $lastRef, $m)) {
        $next = (int) $m[1] + 1;
    }

    $ref = $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    return $this->ensureUniqueReference($ref);
}

private function ensureUniqueReference(string $ref): string
{
    $ref = trim($ref);
    $base = $ref;

    $i = 2;
    // Unique dans toute la base, corbeille et autres agences comprises
    while (\App\Models\Reservation::withoutGlobalScopes()->where('reference', $ref)->exists()) {
        $ref = $base . '-' . $i;
        $i++;
    }

    return $ref;
}

    /** POST /reservations/{reservation}/annuler {penalite, retour: avoir|remboursement, mode_remboursement, motif} */
    public function annuler(Request $request, Reservation $reservation)
{
    $data = $request->validate(self::REGLES_ANNULATION);
    DB::transaction(function () use ($data, $reservation, $request) {
        $res = FacturationService::annulerReservation($reservation, $data, $request->user()?->id);
        if ((float) ($data['penalite'] ?? 0) > 0) {
            $this->tracerPenalite($reservation, 'annulation', (float) $data['penalite'], $data['motif'] ?? null, $res['avoir_id'], $res['facture_id'], $request->user()?->id);
        }
    });

    return response()->json($reservation->fresh()->load(['client', 'produit', 'forfait', 'participants', 'flightDetails', 'factures.paiements']), Response::HTTP_OK);
}

    private const REGLES_ANNULATION = [
        'penalite'           => ['nullable', 'numeric', 'min:0'],
        'retour'             => ['nullable', 'in:avoir,remboursement'],
        'mode_remboursement' => ['nullable', 'in:especes,carte,virement,wave,orange_money,free_money,cheque'],
        'motif'              => ['nullable', 'string', 'max:500'],
    ];

/**
 * POST /reservations/{reservation}/encaisser
 * Enregistre un paiement en 1 seul appel (crée/émet la facture si besoin).
 */
public function encaisser(Request $request, Reservation $reservation)
{
    $data = $request->validate([
        'statut' => ['prohibited'], 'modes.*.statut' => ['prohibited'],
    ] + PaiementController::regles(), PaiementController::messages());

    $userId = $request->user()?->id;

    return DB::transaction(function () use ($data, $reservation, $userId) {
        EncaissementService::encaisser(FacturationService::aEncaisser($reservation), $data, $userId);

        // 3) Retourner la réservation fraîche avec tout le nécessaire
        return response()->json(
            $reservation->fresh()->load([
                'client',
                'produit',
                'forfait',
                'participants',
                'passenger',
                'flightDetails',
                'assuranceDetails',
                'evisaDetails',
                'hotelDetails',
                'carDetails',
                'factures.paiements',
            ]),
            Response::HTTP_CREATED
        );
    });
}

 public function ensureFactureEmise(Reservation $reservation): Facture
{
    return FacturationService::garantir($reservation);
}

public function export(Request $request)
{
    $month = $request->filled('month') ? $request->get('month') : now()->format('Y-m');
    $filename = 'reservations-' . $month . '.xlsx';
    return Excel::download(new ReservationsExport($request), $filename);
}

public function devisPdf(Reservation $reservation)
{
    $reservation->load([
        'client',
        'produit',
        'forfait',
        'participants',
        'flightDetails',
        'assuranceDetails',
        'evisaDetails',
        'hotelDetails',
        'carDetails',
        'factures.paiements',
    ]);

    $devis = [
        'numero'   => 'DEV-' . str_pad((string) $reservation->id, 6, '0', STR_PAD_LEFT),
        'date'     => now()->toDateString(),
        'validite' => now()->addDays(7)->toDateString(),
    ];

    $montantTotal = (float) ($reservation->montant_total ?? 0);

    // Calcul paiement depuis la dernière facture émise
    $facture = $reservation->factures->where('statut', '!=', 'annulee')->sortByDesc('id')->first();
    $paid      = 0;
    $remaining = $montantTotal;
    $payLabel  = 'NON PAYÉ';
    $payPercent = 0;

    if ($facture) {
        $paid = (float) $facture->paiements->where('statut', 'recu')->sum('montant');
        $paid = max(0, min($paid, $montantTotal));
        $remaining  = max(0, $montantTotal - $paid);
        $payPercent = $montantTotal > 0 ? (int) round(($paid / $montantTotal) * 100) : 0;
        if ($paid <= 0)                    $payLabel = 'NON PAYÉ';
        elseif ($paid + 0.001 < $montantTotal) $payLabel = 'PARTIELLEMENT PAYÉ';
        else                               $payLabel = 'PAYÉ';
    }

    $pay = [
        'label'     => $payLabel,
        'paid'      => $paid,
        'remaining' => $remaining,
        'percent'   => $payPercent,
    ];

    // Informations de l'agence émettrice (et non celles d'Universal Tours en dur)
    $agency   = \App\Models\Agency::find($reservation->agency_id);
    $logoPath = $agency?->logoFilePath();

    $pdf = Pdf::loadView('devis', [
        'reservation'  => $reservation,
        'devis'        => $devis,
        'prixPassagers' => TarifsPassagers::prix($reservation),
        'montant_total' => $montantTotal,
        'pay'          => $pay,
        'logoPath'     => $logoPath,
        'agency'       => $agency,
    ])->setPaper('a4');

    return $pdf->stream(NomDocument::devis($reservation, $devis['numero']));
}

/**
 * GET /reservations/{reservation}/penalites
 * Liste toutes les pénalités d'une réservation.
 */
public function penaliteIndex(Reservation $reservation)
{
    $penalites = $reservation->penalites()
        ->with(['imposedBy:id,prenom,nom,email', 'avoir', 'facture'])
        ->get();

    return response()->json($penalites);
}

/**
 * POST /reservations/{reservation}/penalize
 * Pénalité : la réservation continue (une facture de pénalité est émise), ou elle est annulée
 * (`cancel`) et la pénalité est gardée sur ce que le client a payé, le reste lui étant rendu.
 */
public function penalize(Request $request, Reservation $reservation)
{
    $data = $request->validate([
        'type'       => ['required', 'in:annulation,modification,no_show,autre'],
        'montant'    => ['required', 'numeric', 'min:0.01'],
        'traitement' => ['nullable', 'in:deduit_avoir,facture_separee,retenu_paiement'],
        'cancel'     => ['sometimes', 'boolean'],
    ] + self::REGLES_ANNULATION);
    $userId = $request->user()?->id;
    $montant = round((float) $data['montant'], 2);

    return DB::transaction(function () use ($data, $reservation, $userId, $montant) {
        if (! empty($data['cancel'])) {
            $retour = $data['retour'] ?? (($data['traitement'] ?? null) === \App\Models\ReservationPenalite::TRAITEMENT_DEDUIT_AVOIR ? 'avoir' : null);
            $res = FacturationService::annulerReservation($reservation, ['penalite' => $montant, 'retour' => $retour] + $data, $userId);
        } else {
            if ($reservation->statut === Reservation::STATUT_ANNULE) {
                EncaissementService::refus('Cette réservation est déjà annulée.');
            }
            if (($data['traitement'] ?? null) === \App\Models\ReservationPenalite::TRAITEMENT_DEDUIT_AVOIR) {
                EncaissementService::refus("Rendre l'argent en avoir n'est possible qu'en annulant la réservation.");
            }
            $f = Facture::create([
                'agency_id' => $reservation->agency_id, 'reservation_id' => $reservation->id, 'numero' => Facture::generateNumero($reservation->agency_id),
                'date_facture' => now()->toDateString(), 'due_date' => now()->addDays(15)->toDateString(),
                'montant_sous_total' => $montant, 'montant_taxes' => 0, 'montant_total' => $montant, 'statut' => 'emis', 'nature' => Facture::PENALITE,
            ]);
            $res = ['facture_id' => $f->id, 'avoir_id' => null];
        }
        $penalite = $this->tracerPenalite($reservation, $data['type'], $montant, $data['motif'] ?? null, $res['avoir_id'], $res['facture_id'], $userId);

        return response()->json([
            'message'     => 'Pénalité appliquée avec succès.',
            'penalite'    => $penalite->load(['imposedBy:id,prenom,nom', 'avoir', 'facture']),
            'reservation' => $reservation->fresh()->load(['client', 'penalites.imposedBy:id,prenom,nom', 'penalites.avoir', 'penalites.facture']),
        ], Response::HTTP_CREATED);
    });
}

private function tracerPenalite(Reservation $reservation, string $type, float $montant, ?string $motif, ?int $avoirId, ?int $factureId, ?int $userId): \App\Models\ReservationPenalite
{
    $p = \App\Models\ReservationPenalite::create([
        'reservation_id' => $reservation->id, 'imposed_by_user_id' => $userId, 'avoir_id' => $avoirId, 'facture_id' => $factureId, 'type' => $type,
        'traitement' => $avoirId ? \App\Models\ReservationPenalite::TRAITEMENT_DEDUIT_AVOIR : ($type === 'annulation' ? \App\Models\ReservationPenalite::TRAITEMENT_RETENU_PAIEMENT : \App\Models\ReservationPenalite::TRAITEMENT_FACTURE_SEPAREE),
        'montant' => $montant, 'motif' => $motif, 'imposed_at' => now(),
    ]);
    $client = trim(($reservation->client?->prenom ?? '') . ' ' . ($reservation->client?->nom ?? ''));
    \App\Services\NotificationService::notifyAll(
        type:  'penalty_applied',
        title: 'Pénalité de ' . EncaissementService::money($montant) . ($client ? " : {$client}" : ''),
        body:  \App\Services\NotificationService::phrases(
            "Réservation {$reservation->reference}",
            match ($p->traitement) {
                \App\Models\ReservationPenalite::TRAITEMENT_DEDUIT_AVOIR => "Elle est retirée de l'avoir du client",
                \App\Models\ReservationPenalite::TRAITEMENT_FACTURE_SEPAREE => 'Elle reste à encaisser, sur une facture à part',
                default => "Elle est gardée sur ce que le client avait payé",
            },
            $motif ? "Motif : {$motif}" : null,
        ),
        url:   "/reservations/{$reservation->id}",
        data:  ['reservation_id' => $reservation->id, 'penalite_id' => $p->id],
    );

    return $p;
}

/**
 * DELETE /penalites/{penalite}
 * Retire une pénalité et annule sa facture si elle n'est pas payée (responsables et comptable).
 */
public function penaliteDestroy(Request $request, \App\Models\ReservationPenalite $penalite)
{
    $user = $request->user();
    if (!$user || !in_array(strtolower((string) $user->role), \App\Models\User::ROLES_FINANCES, true)) {
        return response()->json(['message' => 'Retirer une pénalité est réservé aux responsables et au comptable.'], 403);
    }
    if ($penalite->reservation?->statut === Reservation::STATUT_ANNULE) {
        return response()->json(['message' => "Cette pénalité fait partie d'une annulation : elle ne se retire pas."], 422);
    }
    if (($f = $penalite->facture) && $f->statut !== 'annule') {
        if ((float) $f->paiements()->where('statut', 'recu')->sum('montant') > 0.5) {
            return response()->json(['message' => "Cette pénalité a été payée : annulez d'abord son paiement."], 422);
        }
        $f->update(['statut' => 'annule', 'motif_annulation' => 'Pénalité retirée', 'annulee_le' => now(), 'annulee_par' => $user->id]);
    }

    $reservationId = $penalite->reservation_id;
    $penalite->delete();

    return response()->json(['message' => 'Pénalité supprimée.', 'reservation_id' => $reservationId]);
}

}
