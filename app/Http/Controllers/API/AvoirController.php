<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientAvoir;
use App\Models\User;
use App\Services\AvoirService;
use App\Support\RecuPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AvoirController extends Controller
{
    // ─── Liste paginée ────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        // Les mouvements annulés restent dans la liste, barrés
        $q = ClientAvoir::avecAnnules()->with(['client:id,prenom,nom,email,telephone', 'user:id,nom,prenom', 'facture:id,numero', ClientAvoir::AVEC_CREATEUR])
            ->creePar($request->integer('cree_par') ?: null)
            ->orderByDesc('created_at');

        if ($clientId = $request->get('client_id')) {
            $q->where('client_id', (int) $clientId);
        }

        if (($type = $request->get('type')) === 'annule') {
            $q->whereNotNull('annule_le');
        } elseif ($type) {
            $q->where('type', $type)->whereNull('annule_le');
        }

        if ($search = $request->get('search')) {
            $q->whereHas('client', function ($sub) use ($search) {
                $sub->where('nom', 'like', "%$search%")
                    ->orWhere('prenom', 'like', "%$search%")
                    ->orWhere('email', 'like', "%$search%");
            });
        }

        return $q->paginate(min(100, max(1, (int) $request->get('per_page', 15))));
    }

    // ─── Détail d'un mouvement ────────────────────────────────────────────────

    public function show(ClientAvoir $avoir)
    {
        $avoir->load(['client:id,prenom,nom,email,telephone', 'user:id,nom,prenom', ClientAvoir::AVEC_CREATEUR, 'facture:id,numero,montant_total,reservation_id,demande_visa_id', 'paiement:id,montant,mode_paiement,date_paiement,statut']);
        return response()->json([
            'avoir'        => $avoir,
            'solde_actuel' => ClientAvoir::soldeForClient((int) $avoir->client_id),
            'remboursement'=> str_starts_with((string) $avoir->reference, 'AV-RMB'),
            'annulable'    => $avoir->annulable(),
            'annule_par'   => $avoir->annule_par ? trim((string) User::find($avoir->annule_par)?->prenom . ' ' . (string) User::find($avoir->annule_par)?->nom) : null,
        ]);
    }

    // ─── Corriger un mouvement (référence, date, notes) ──────────────────────

    /**
     * Le montant et le type ne se modifient pas : ils fondent le solde du client.
     * Pour corriger un montant, annuler le mouvement puis en saisir un nouveau.
     */
    public function update(Request $request, ClientAvoir $avoir)
    {
        $this->authorize('update', $avoir);
        abort_if($avoir->annule_le !== null, 422, 'Ce mouvement est annulé : il ne se modifie plus.');
        $data = $request->validate([
            'reference'  => 'sometimes|nullable|string|max:100',
            'notes'      => 'sometimes|nullable|string|max:1000',
            'date_avoir' => 'sometimes|nullable|date',
        ]);
        if (array_key_exists('reference', $data) && blank($data['reference'])) {
            unset($data['reference']); // la référence reste obligatoire
        }
        $avoir->update($data);
        return response()->json($avoir->fresh(['client:id,prenom,nom,email,telephone', 'user:id,nom,prenom', 'facture:id,numero']));
    }

    // ─── Reçu PDF (dépôt, utilisation ou remboursement) ──────────────────────

    public function recu(ClientAvoir $avoir)
    {
        abort_if($avoir->annule_le !== null, 422, "Il n'y a pas de reçu pour un mouvement annulé.");

        return RecuPdf::avoir($avoir)->stream("recu-{$avoir->reference}.pdf", ['Attachment' => false]);
    }

    // ─── Statistiques globales du portefeuille (KPI) ──────────────────────────

    /**
     * Agrégats calculés en SQL (et non en chargeant toutes les lignes côté front).
     *
     * Une seule requête groupée par `type` ramène les sommes ; le décompte des
     * clients distincts est une seconde requête légère. Tout passe par le modèle
     * `ClientAvoir`, donc le global scope multi-tenant filtre déjà sur l'agence
     * courante.
     */
    public function stats()
    {
        $totaux = ClientAvoir::query()
            ->selectRaw('type, COALESCE(SUM(montant), 0) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $totalDepots = (float) ($totaux['depot'] ?? 0);
        $totalUtil   = (float) ($totaux['utilisation'] ?? 0);

        return response()->json([
            'total_depots'       => $totalDepots,
            'total_utilisations' => $totalUtil,
            'solde_global'       => $totalDepots - $totalUtil,
            'nb_clients'         => (int) ClientAvoir::distinct()->count('client_id'),
        ]);
    }

    // ─── Solde d'un client ────────────────────────────────────────────────────

    public function solde(Client $client)
    {
        $solde = ClientAvoir::soldeForClient($client->id);
        return response()->json([
            'client_id' => $client->id,
            'solde'     => $solde,
        ]);
    }

    // ─── Historique d'un client ───────────────────────────────────────────────

    public function clientHistory(Client $client)
    {
        $avoirs = ClientAvoir::with(['user:id,nom,prenom', 'facture:id,numero'])
            ->where('client_id', $client->id)
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json([
            'solde'  => ClientAvoir::soldeForClient($client->id),
            'avoirs' => $avoirs,
        ]);
    }

    // ─── Créer un dépôt ou une utilisation ───────────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            // Multi-tenancy : client et facture doivent appartenir à l'agence courante
            'client_id'  => ['required', existsInTenant('clients')],
            'type'       => 'required|in:depot,utilisation',
            'montant'    => 'required|numeric|min:1',
            'facture_id' => ['nullable', existsInTenant('factures')],
            'reference'  => 'nullable|string|max:100',
            'notes'      => 'nullable|string|max:1000',
            'date_avoir' => 'nullable|date',
            // Remboursement au client (sortie d'argent) : une utilisation sans facture
            'remboursement'      => 'sometimes|boolean',
            'mode_remboursement' => 'nullable|in:especes,wave,orange_money,free_money,virement,cheque',
        ]);
        $remboursement = (bool) ($data['remboursement'] ?? false);

        // Utiliser l'avoir sur une facture, c'est la payer : un vrai paiement « avoir » est
        // enregistré (la facture baisse ET le solde du client baisse), jamais l'un sans l'autre.
        if ($data['type'] === 'utilisation' && ! $remboursement && ! empty($data['facture_id'])) {
            $facture = \App\Models\Facture::findOrFail($data['facture_id']);
            if ((int) $facture->clientId() !== (int) $data['client_id']) {
                return response()->json(['message' => "Cette facture n'appartient pas à ce client.", 'errors' => ['facture_id' => ["Cette facture n'appartient pas à ce client."]]], 422);
            }
            $p = \App\Services\EncaissementService::encaisser($facture, [
                'montant' => $data['montant'], 'mode_paiement' => \App\Models\Paiement::MODE_AVOIR,
                'reference' => $data['reference'] ?? null, 'date_paiement' => $data['date_avoir'] ?? null, 'notes' => $data['notes'] ?? null,
            ], $request->user()?->id);
            $avoir = ClientAvoir::where('paiement_id', $p->id)->with(['client:id,prenom,nom', 'user:id,nom,prenom', 'facture:id,numero'])->firstOrFail();

            return response()->json(['avoir' => $avoir, 'solde_apres' => (float) $avoir->solde_apres, 'paiement_id' => $p->id], 201);
        }

        if ($remboursement) {
            $data['type'] = 'utilisation';
            $data['facture_id'] = null;
            $modes = ['especes' => 'espèces', 'wave' => 'Wave', 'orange_money' => 'Orange Money', 'free_money' => 'Mixx by Yas',
                'virement' => 'virement', 'cheque' => 'chèque'];
            $mode = $modes[$data['mode_remboursement'] ?? ''] ?? null;
            $data['notes'] = trim('Remboursement au client' . ($mode ? " ({$mode})" : '') . '. ' . ($data['notes'] ?? ''));
        }

        return DB::transaction(function () use ($data, $request, $remboursement) {
            $clientId = (int) $data['client_id'];

            // Calcul du solde courant (verrouillé pour éviter la concurrence)
            $depots       = ClientAvoir::where('client_id', $clientId)->where('type', 'depot')->lockForUpdate()->sum('montant');
            $utilisations = ClientAvoir::where('client_id', $clientId)->where('type', 'utilisation')->lockForUpdate()->sum('montant');
            $soldeCourant = max(0, (float) $depots - (float) $utilisations);

            if ($data['type'] === 'utilisation') {
                if ((float) $data['montant'] > $soldeCourant) {
                    return response()->json([
                        'message'        => "Solde insuffisant. Le client dispose de " . number_format($soldeCourant, 2) . " XOF.",
                        'solde_disponible' => $soldeCourant,
                    ], 422);
                }
                $soldeApres = $soldeCourant - (float) $data['montant'];
            } else {
                $soldeApres = $soldeCourant + (float) $data['montant'];
            }

            $prefix = $remboursement ? 'AV-RMB' : ($data['type'] === 'depot' ? 'AV-DEP' : 'AV-UTL');
            $autoRef = $prefix . '-' . now()->format('ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $avoir = ClientAvoir::create([
                'client_id'  => $clientId,
                'user_id'    => $request->user()?->id,
                'facture_id' => $data['facture_id'] ?? null,
                'type'       => $data['type'],
                'montant'    => (float) $data['montant'],
                'solde_apres'=> $soldeApres,
                'reference'  => !empty($data['reference']) ? $data['reference'] : $autoRef,
                'notes'      => $data['notes'] ?? null,
                'date_avoir' => $data['date_avoir'] ?? now()->toDateString(),
            ]);

            $avoir->load(['client:id,prenom,nom', 'user:id,nom,prenom', 'facture:id,numero']);

            return response()->json([
                'avoir'      => $avoir,
                'solde_apres'=> $soldeApres,
            ], 201);
        });
    }

    // ─── Annuler (responsables) ───────────────────────────────────────────────

    /** POST /avoirs/{avoir}/annuler {motif} : le mouvement reste visible, barré, et ne compte plus. */
    public function annuler(Request $request, ClientAvoir $avoir)
    {
        $this->authorize('delete', $avoir);
        $data = $request->validate(['motif' => ['required', 'string', 'max:500']], ['motif.required' => 'Indiquez pourquoi ce mouvement est annulé.']);
        $a = AvoirService::annuler($avoir, trim($data['motif']), $request->user()?->id);

        return response()->json([
            'message' => 'Mouvement annulé.', 'avoir' => $a->load(['client:id,prenom,nom', 'facture:id,numero']),
            'solde_actuel' => ClientAvoir::soldeForClient((int) $a->client_id),
        ]);
    }

    /** Ancienne suppression : elle annule aussi. Un paiement par avoir demande un motif (annuler). */
    public function destroy(Request $request, ClientAvoir $avoir)
    {
        $this->authorize('delete', $avoir);
        if ($avoir->paiement_id !== null) {
            return response()->json(['message' => "Cette utilisation est le paiement d'une facture : annulez-la en indiquant le motif."], 422);
        }
        AvoirService::annuler($avoir, null, $request->user()?->id);

        return response()->noContent();
    }
}
