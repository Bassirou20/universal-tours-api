<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Cotation;
use App\Models\DemandeVisa;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\Voyage;
use App\Support\Coffre;
use Illuminate\Http\Request;

/**
 * Recherche globale (palette Ctrl+K) : clients, réservations, demandes de visa,
 * factures et cotations de l'agence courante. Le Global Scope multi-agences s'applique à
 * toutes ces requêtes Eloquent : aucune donnée d'une autre agence ne remonte.
 */
class SearchController extends Controller
{
    private const LIMIT = 5;

    /** GET /search?q= */
    public function __invoke(Request $request)
    {
        $q = trim((string) $request->get('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['clients' => [], 'reservations' => [], 'visas' => [], 'factures' => [], 'cotations' => [], 'voyages' => [], 'inscriptions' => []]);
        }
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';

        $matchClient = function ($c) use ($like) {
            $c->where('nom', 'like', $like)
              ->orWhere('prenom', 'like', $like)
              ->orWhere('email', 'like', $like)
              ->orWhere('telephone', 'like', $like)
              ->orWhereRaw("CONCAT(COALESCE(prenom,''),' ',COALESCE(nom,'')) like ?", [$like])
              ->orWhereRaw("CONCAT(COALESCE(nom,''),' ',COALESCE(prenom,'')) like ?", [$like]);
        };
        $name = fn ($c) => $c ? trim(($c->prenom ?? '') . ' ' . ($c->nom ?? '')) : null;

        $clients = Client::query()->where($matchClient)->orderBy('nom')->limit(self::LIMIT)
            ->get(['id', 'nom', 'prenom', 'telephone', 'email'])
            ->map(fn ($c) => [
                'id' => $c->id, 'nom' => $name($c), 'telephone' => $c->telephone, 'email' => $c->email,
            ]);

        $reservations = Reservation::query()
            ->with(['client' => fn ($c) => $c->withTrashed()->select('id', 'nom', 'prenom')])
            ->where(fn ($w) => $w->where('reference', 'like', $like)->orWhereHas('client', $matchClient))
            ->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'reference', 'type', 'statut', 'montant_total', 'client_id'])
            ->map(fn ($r) => [
                'id' => $r->id, 'reference' => $r->reference, 'type' => $r->type, 'statut' => $r->statut,
                'montant_total' => (float) $r->montant_total, 'client' => $name($r->client),
            ]);

        $visas = DemandeVisa::query()
            ->with(['client' => fn ($c) => $c->withTrashed()->select('id', 'nom', 'prenom')])
            ->withCount('demandeurs')
            ->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('pays_destination', 'like', $like)
                ->orWhereHas('client', $matchClient)
                ->orWhereHas('demandeurs', fn ($d) => $d->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)
                    ->orWhere('passeport_index', Coffre::empreinte($q))))
            ->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'reference', 'pays_destination', 'statut', 'montant_total', 'client_id'])
            ->map(fn ($v) => [
                'id' => $v->id, 'reference' => $v->reference, 'pays' => $v->pays_destination, 'statut' => $v->statut,
                'demandeurs' => $v->demandeurs_count, 'montant_total' => (float) $v->montant_total, 'client' => $name($v->client),
            ]);

        $withClient = fn ($c) => $c->withTrashed()->select('id', 'nom', 'prenom');
        $factures = Facture::query()
            ->with(['reservation.client' => $withClient, 'demandeVisa.client' => $withClient, 'inscription.client' => $withClient, 'dossier.client' => $withClient])
            // Les factures d'achat regroupées : on montre la facture de leur dossier
            ->whereNull('groupe_id')
            ->where(fn ($w) => $w->where('numero', 'like', $like)
                ->orWhereHas('dossier', fn ($d) => $d->where('reference', 'like', $like)->orWhereHas('client', $matchClient))
                ->orWhereHas('reservation', fn ($r) => $r->where('reference', 'like', $like)->orWhereHas('client', $matchClient))
                ->orWhereHas('demandeVisa', fn ($r) => $r->where('reference', 'like', $like)->orWhereHas('client', $matchClient))
                ->orWhereHas('inscription', fn ($r) => $r->where('reference', 'like', $like)->orWhereHas('client', $matchClient)))
            ->orderByDesc('id')->limit(self::LIMIT)
            ->get()
            ->map(fn ($f) => [
                'id' => $f->id, 'numero' => $f->numero, 'statut' => $f->statut,
                'montant_total' => (float) $f->montant_total,
                'client' => $name($f->reservation?->client ?? $f->demandeVisa?->client ?? $f->inscription?->client ?? $f->dossier?->client),
            ]);

        // Les devis ne sont pas ouverts au profil Comptable
        $cotations = $request->user()?->isComptable() ? collect() : Cotation::query()
            ->with(['client:id,nom,prenom'])
            ->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('titre', 'like', $like)
                ->orWhere('destination', 'like', $like)->orWhereHas('client', $matchClient))
            ->orderByDesc('updated_at')->limit(self::LIMIT)
            ->get(['id', 'reference', 'titre', 'statut', 'prix_par_pax', 'client_id'])
            ->map(fn ($c) => [
                'id' => $c->id, 'reference' => $c->reference, 'titre' => $c->titre, 'statut' => $c->statut,
                'prix_par_pax' => $c->prix_par_pax, 'client' => $name($c->client),
            ]);

        $voyages = Voyage::query()
            ->where(fn ($w) => $w->where('nom', 'like', $like)->orWhere('destination', 'like', $like)->orWhere('categorie', 'like', $like))
            ->orderBy('nom')->limit(self::LIMIT)->get(['id', 'nom', 'categorie', 'actif'])
            ->map(fn ($v) => $v->only(['id', 'nom', 'categorie', 'actif']));

        $inscriptions = Inscription::query()->with(['client', 'depart.voyage'])
            ->where(fn ($w) => $w->where('reference', 'like', $like)->orWhereHas('client', $matchClient)
                ->orWhereHas('voyageurs', fn ($v) => $v->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)))
            ->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn ($i) => [
                'id' => $i->id, 'reference' => $i->reference, 'statut' => $i->statut, 'voyage' => $i->intitule(),
                'montant_total' => $i->montant_total, 'client' => $name($i->client),
            ]);

        return response()->json(compact('clients', 'reservations', 'visas', 'factures', 'cotations', 'voyages', 'inscriptions'));
    }
}
