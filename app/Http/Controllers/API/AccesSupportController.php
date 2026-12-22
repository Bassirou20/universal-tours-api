<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\AccesSupportMail;
use App\Mail\MessageProprietaireMail;
use App\Models\AccesSupport;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

/**
 * Le super-admin demande à entrer dans une agence ; le propriétaire accorde (pour 1, 4 ou
 * 24 heures), refuse, ou met fin à l'accès. Tout passe par une notification, un e-mail et
 * le journal d'activité de l'agence. Voir App\Models\AccesSupport.
 */
class AccesSupportController extends Controller
{
    // ── Côté super-admin ─────────────────────────────────────────────────────

    /** GET /super-admin/agencies/{agency}/acces : la demande en cours ou l'accès ouvert. */
    public function etat(Request $request, Agency $agency)
    {
        $a = $this->derniere($agency, $request->user());

        return response()->json(['acces' => $a && in_array($a->etat(), [AccesSupport::EN_ATTENTE, AccesSupport::ACCORDEE], true) ? $a->presenter() : null]);
    }

    /** POST /super-admin/agencies/{agency}/acces { motif, duree_heures } */
    public function demander(Request $request, Agency $agency)
    {
        $data = $request->validate([
            'motif' => ['required', 'string', 'min:5', 'max:500'],
            'duree_heures' => ['required', 'integer', Rule::in(AccesSupport::DUREES)],
        ], [
            'motif.required' => 'Dites au propriétaire quel problème vous voulez régler.',
            'motif.min' => 'Dites au propriétaire quel problème vous voulez régler.',
            'motif.max' => 'Le motif ne doit pas dépasser 500 caractères.',
            'duree_heures.*' => 'Choisissez 1, 4 ou 24 heures.',
        ]);
        $sa = $request->user();
        $deja = $this->derniere($agency, $sa);
        if ($deja && in_array($deja->etat(), [AccesSupport::EN_ATTENTE, AccesSupport::ACCORDEE], true)) {
            return response()->json(['message' => $deja->etat() === AccesSupport::ACCORDEE
                ? 'Votre accès à cette agence est déjà ouvert.'
                : 'Une demande attend déjà la réponse du propriétaire.', 'acces' => $deja->presenter()], 409);
        }
        $decideurs = AccesSupport::decideurs($agency);
        if ($decideurs->isEmpty()) {
            return response()->json(['message' => "Cette agence n'a ni propriétaire ni administrateur actif pour répondre. Écrivez-leur d'abord pour rétablir un compte."], 422);
        }

        $a = AccesSupport::create(['agency_id' => $agency->id, 'demande_par' => $sa->id, 'motif' => trim($data['motif']),
            'duree_heures' => $data['duree_heures'], 'statut' => AccesSupport::EN_ATTENTE]);
        $a->load('agency', 'demandeur');
        $duree = $a->duree_heures === 1 ? '1 heure' : "{$a->duree_heures} heures";
        foreach ($decideurs as $u) {
            NotificationService::notifyUser($u->id, 'acces_support', "L'équipe Hironda demande l'accès à votre agence",
                NotificationService::phrases("Pourquoi : {$a->motif}", "Pendant {$duree} à partir de votre accord"), '/agency/settings#acces-support', ['acces_id' => $a->id]);
        }
        $this->journal($agency, $sa, "Accès du support demandé pour {$duree} : {$a->motif}");
        defer(function () use ($decideurs, $a) {
            foreach ($decideurs as $u) {
                AccesSupportMail::envoyer($u, AccesSupportMail::DEMANDE, $a);
            }
        });

        return response()->json(['acces' => $a->presenter(), 'destinataires' => $decideurs->map(fn (User $u) => trim("{$u->prenom} {$u->nom}") ?: $u->email)->values()], 201);
    }

    /** DELETE /super-admin/agencies/{agency}/acces : retirer sa demande ou quitter l'agence pour de bon. */
    public function retirer(Request $request, Agency $agency)
    {
        $a = $this->derniere($agency, $request->user());
        if (! $a || ! in_array($a->etat(), [AccesSupport::EN_ATTENTE, AccesSupport::ACCORDEE], true)) {
            return response()->json(['message' => 'Rien à retirer : aucune demande ni accès en cours.']);
        }
        $ouvert = $a->etat() === AccesSupport::ACCORDEE;
        $a->forceFill($ouvert ? ['statut' => AccesSupport::TERMINEE, 'termine_le' => now()] : ['statut' => AccesSupport::ANNULEE])->save();
        $this->journal($agency, $request->user(), $ouvert ? 'Le support a quitté l’agence et rendu son accès' : 'Demande d’accès du support retirée');

        return response()->json(['message' => $ouvert ? 'Accès rendu à l’agence.' : 'Demande retirée.']);
    }

    /** POST /super-admin/agencies/{agency}/ecrire { sujet, message } : e-mail au propriétaire. */
    public function ecrire(Request $request, Agency $agency)
    {
        $data = $request->validate([
            'sujet' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
        ], ['sujet.required' => 'Écrivez le sujet du message.', 'message.required' => 'Écrivez le message.']);
        $proprietaire = AccesSupport::decideurs($agency)->first();
        if (! $proprietaire?->email) {
            return response()->json(['message' => "Cette agence n'a pas de propriétaire actif avec une adresse e-mail."], 422);
        }
        try {
            Mail::to($proprietaire->email)->send(new MessageProprietaireMail($proprietaire, $agency, trim($data['sujet']), trim($data['message'])));
        } catch (\Throwable $e) {
            Log::warning('Message au propriétaire non parti', ['agency_id' => $agency->id, 'erreur' => $e->getMessage()]);

            return response()->json(['message' => "Le message n'est pas parti : le service d'envoi d'e-mails a refusé. Réessayez dans quelques minutes."], 502);
        }
        $this->journal($agency, $request->user(), 'Message de l’équipe Hironda : ' . trim($data['sujet']));

        return response()->json(['message' => 'Message envoyé à ' . (trim("{$proprietaire->prenom} {$proprietaire->nom}") ?: $proprietaire->email) . '.']);
    }

    // ── Côté agence ──────────────────────────────────────────────────────────

    /** GET /agency/acces-support : les dernières demandes, et si je peux y répondre. */
    public function liste(Request $request)
    {
        $agency = current_agency();
        $demandes = AccesSupport::query()->where('agency_id', $agency->id)->with('demandeur', 'decideur')->latest('id')->limit(10)->get();

        return response()->json([
            'data' => $demandes->map(fn (AccesSupport $a) => $a->presenter())->values(),
            'peut_repondre' => AccesSupport::decideurs($agency)->contains('id', $request->user()->id),
        ]);
    }

    /** POST /agency/acces-support/{id}/accorder */
    public function accorder(Request $request, int $id)
    {
        $a = $this->aRepondre($request, $id);
        $a->forceFill(['statut' => AccesSupport::ACCORDEE, 'decide_par' => $request->user()->id, 'decide_le' => now(),
            'expire_le' => now()->addHours($a->duree_heures)])->save();
        $a->load('agency', 'demandeur', 'decideur');
        $this->apresReponse($a, AccesSupportMail::ACCORDEE, 'Accès accordé à ' . ($a->agency?->name ?? "l'agence"),
            'Jusqu’au ' . $a->expire_le->locale('fr')->isoFormat('D MMMM [à] H[ h ]mm'));
        $this->journal($a->agency, $request->user(), 'Accès du support accordé jusqu’au ' . $a->expire_le->format('d/m/Y à H:i'));

        return response()->json(['acces' => $a->presenter(), 'message' => 'Accès accordé.']);
    }

    /** POST /agency/acces-support/{id}/refuser { reponse? } */
    public function refuser(Request $request, int $id)
    {
        $reponse = $request->validate(['reponse' => ['nullable', 'string', 'max:500']])['reponse'] ?? null;
        $a = $this->aRepondre($request, $id);
        $a->forceFill(['statut' => AccesSupport::REFUSEE, 'decide_par' => $request->user()->id, 'decide_le' => now(), 'reponse' => $reponse ? trim($reponse) : null])->save();
        $a->load('agency', 'demandeur', 'decideur');
        $this->apresReponse($a, AccesSupportMail::REFUSEE, 'Accès refusé : ' . ($a->agency?->name ?? "l'agence"), $a->reponse);
        $this->journal($a->agency, $request->user(), 'Accès du support refusé' . ($a->reponse ? " : {$a->reponse}" : ''));

        return response()->json(['acces' => $a->presenter(), 'message' => 'Demande refusée.']);
    }

    /** POST /agency/acces-support/{id}/terminer : fermer l'accès avant l'heure. Propriétaire ou administrateur. */
    public function terminer(Request $request, int $id)
    {
        $a = AccesSupport::query()->where('agency_id', current_agency()->id)->findOrFail($id);
        if ($a->etat() !== AccesSupport::ACCORDEE) {
            return response()->json(['message' => "Cet accès n'est plus ouvert."], 409);
        }
        $a->forceFill(['statut' => AccesSupport::TERMINEE, 'termine_le' => now()])->save();
        $a->load('agency', 'demandeur', 'decideur');
        if ($a->demande_par) {
            NotificationService::notifyUser($a->demande_par, 'acces_support', 'Accès fermé : ' . ($a->agency?->name ?? "l'agence"),
                NotificationService::nom($request->user()) . " a mis fin à votre accès.", '/super-admin/agencies', ['acces_id' => $a->id]);
        }
        $this->journal($a->agency, $request->user(), 'Accès du support fermé avant l’heure');

        return response()->json(['acces' => $a->presenter(), 'message' => 'Accès fermé.']);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function derniere(Agency $agency, User $sa): ?AccesSupport
    {
        return AccesSupport::query()->where('agency_id', $agency->id)->where('demande_par', $sa->id)->with('agency', 'demandeur', 'decideur')->latest('id')->first();
    }

    /** Une demande en attente de l'agence, et une personne qui a le droit d'y répondre. */
    private function aRepondre(Request $request, int $id): AccesSupport
    {
        $agency = current_agency();
        $a = AccesSupport::query()->where('agency_id', $agency->id)->findOrFail($id);
        abort_unless(AccesSupport::decideurs($agency)->contains('id', $request->user()->id), 403,
            "Seul le propriétaire de l'agence peut répondre à cette demande.");
        abort_unless($a->etat() === AccesSupport::EN_ATTENTE, 409,
            $a->etat() === 'expiree' ? 'Cette demande a plus de 48 heures : elle ne vaut plus. Le support en refera une si besoin.' : 'Quelqu’un a déjà répondu à cette demande.');

        return $a;
    }

    private function apresReponse(AccesSupport $a, string $cas, string $titre, ?string $texte): void
    {
        $sa = $a->demandeur;
        if (! $sa) {
            return;
        }
        NotificationService::notifyUser($sa->id, 'acces_support', $titre, $texte, '/super-admin/agencies', ['acces_id' => $a->id]);
        defer(fn () => AccesSupportMail::envoyer($sa, $cas, $a));
    }

    /** Ligne du journal de l'agence (agency_id explicite : le super-admin n'a pas d'agence). */
    private function journal(?Agency $agency, ?User $auteur, string $description): void
    {
        if (! $agency) {
            return;
        }
        try {
            ActivityLog::create(['agency_id' => $agency->id, 'user_id' => $auteur?->id, 'action' => 'acces_support',
                'description' => mb_substr($description, 0, 255), 'ip_address' => request()?->ip()]);
        } catch (\Throwable $e) {
            Log::warning('Journal de l’accès du support non écrit', ['agency_id' => $agency->id, 'erreur' => $e->getMessage()]);
        }
    }
}
