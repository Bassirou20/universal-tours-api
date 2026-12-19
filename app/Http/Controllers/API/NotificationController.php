<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class NotificationController extends Controller
{
    /** Familles de types, pour filtrer la liste (ex. ?groupe=paiements). */
    private const GROUPES = [
        'reservations' => ['reservation_created', 'reservation_confirmed', 'reservation_cancelled', 'penalty_applied', 'rappels', 'clients_a_relancer', 'taches_du_jour', 'tache_assignee'],
        'paiements'    => ['payment_received', 'invoice_paid', 'invoice_overdue', 'client_justificatif'],
        'visas'        => ['visa_created', 'visa_granted', 'visa_refused', 'client_piece'],
        'voyages'      => ['inscription_created', 'inscription_cancelled', 'inscription_sans_acompte', 'place_liberee', 'depart_annule', 'proposition_acceptee', 'proposition_question'],
        'compte'       => ['user_created', 'password_reset', 'subscription_activated', 'subscription_reminder',
                           'subscription_trial_ending', 'subscription_trial_ended',
                           'subscription_past_due', 'subscription_suspended', 'platform_announcement', 'daily_summary'],
        'plateforme'   => ['new_subscriber', 'new_paid_subscriber', 'access_request', 'subscription_checkout',
                           'subscription_renewed', 'subscription_plan_changed', 'subscription_payment_failed', 'enterprise_request'],
    ];

    /**
     * Liste paginée des notifications de l'utilisateur connecté.
     * Dossier : ?dossier=reception (défaut) | non_lues | importantes | archives ;
     * ?garder=ID garde cette notification dans « non_lues » (celle en cours de lecture).
     * Filtres : ?statut=unread|read, ?groupe=reservations|paiements|visas|voyages|compte|plateforme,
     * ?type=…, ?search=… ; la réponse ajoute `unread_count` (toutes notifications).
     */
    public function index(Request $request)
    {
        $perPage = max(1, min((int) $request->get('per_page', 15), 50));
        $q = Notification::forUser(Auth::id())->orderByDesc('created_at')->orderByDesc('id');

        match ($request->get('dossier')) {
            'archives'    => $q->whereNotNull('archived_at'),
            'importantes' => $q->whereNotNull('important_at'),
            'non_lues'    => $q->reception()->where(fn ($w) => $w->whereNull('read_at')->orWhere('id', (int) $request->get('garder'))),
            default       => $q->reception(),
        };

        $statut = $request->get('statut') ?? ($request->boolean('unread_only') ? 'unread' : null);
        if ($statut === 'unread') {
            $q->unread();
        } elseif ($statut === 'read') {
            $q->whereNotNull('read_at');
        }
        if ($groupe = self::GROUPES[$request->get('groupe')] ?? null) {
            $q->whereIn('type', $groupe);
        }
        if ($request->filled('type')) {
            $q->where('type', $request->get('type'));
        }
        if ($request->filled('search')) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->get('search'))) . '%';
            $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('body', 'like', $like));
        }

        return response()->json(array_merge($q->paginate($perPage)->toArray(), [
            'unread_count' => Notification::forUser(Auth::id())->reception()->unread()->count(),
        ]));
    }

    /** Compteur de notifications non lues : endpoint léger pour le polling. */
    public function unreadCount()
    {
        return response()->json(['count' => Notification::forUser(Auth::id())->reception()->unread()->count()]);
    }

    /** Compteurs de la boîte : dossiers, et non lues par famille. */
    public function compteurs()
    {
        $t = Notification::forUser(Auth::id())->selectRaw(
            'SUM(archived_at IS NULL) AS reception, SUM(archived_at IS NULL AND read_at IS NULL) AS non_lues, '
            . 'SUM(important_at IS NOT NULL) AS importantes, SUM(archived_at IS NOT NULL) AS archives'
        )->toBase()->first();
        $parType = Notification::forUser(Auth::id())->reception()->unread()
            ->groupBy('type')->selectRaw('type, COUNT(*) AS n')->toBase()->pluck('n', 'type');

        return response()->json([
            'reception'   => (int) $t->reception,
            'non_lues'    => (int) $t->non_lues,
            'importantes' => (int) $t->importantes,
            'archives'    => (int) $t->archives,
            'groupes'     => collect(self::GROUPES)->map(fn ($types) => (int) $parType->only($types)->sum()),
        ]);
    }

    /** Une même action sur une ou plusieurs notifications de l'utilisateur. */
    public function lot(Request $request)
    {
        $v = $request->validate([
            'ids'    => ['required', 'array', 'min:1', 'max:100'],
            'ids.*'  => ['integer'],
            'action' => ['required', 'in:lu,non_lu,important,non_important,archiver,desarchiver,supprimer'],
        ]);
        $q = fn () => Notification::forUser(Auth::id())->whereIn('id', $v['ids']);

        $n = match ($v['action']) {
            'lu'            => $q()->unread()->update(['read_at' => now()]),
            // « À revoir » : revient dans la boîte si elle était archivée
            'non_lu'        => $q()->update(['read_at' => null, 'archived_at' => null]),
            'important'     => $q()->whereNull('important_at')->update(['important_at' => now()]),
            'non_important' => $q()->update(['important_at' => null]),
            'archiver'      => $q()->update(['archived_at' => now(), 'read_at' => \DB::raw('COALESCE(read_at, NOW())')]),
            'desarchiver'   => $q()->update(['archived_at' => null]),
            'supprimer'     => $q()->delete(),
        };

        return response()->json(['ok' => true, 'count' => $n]);
    }

    /**
     * Détail d'une notification : la notification + son contexte recalculé
     * maintenant (état actuel de la facture, de la réservation, du visa…).
     */
    public function show($id)
    {
        $n = Notification::forUser(Auth::id())->findOrFail($id);
        return response()->json([
            'notification' => $n,
            'contexte'     => \App\Services\NotificationContext::build($n),
        ]);
    }

    /** Marquer une notification comme lue. */
    public function markAsRead($id)
    {
        $n = Notification::forUser(Auth::id())->findOrFail($id);
        if (is_null($n->read_at)) {
            $n->forceFill(['read_at' => now()])->save();
        }
        return response()->json(['ok' => true]);
    }

    /** Marquer une notification comme non lue (« à revoir »). */
    public function markAsUnread($id)
    {
        Notification::forUser(Auth::id())->findOrFail($id)->forceFill(['read_at' => null, 'archived_at' => null])->save();
        return response()->json(['ok' => true]);
    }

    /** Marquer toutes comme lues (ou celles d'une famille : ?groupe=…). */
    public function markAllAsRead(Request $request)
    {
        $groupe = self::GROUPES[$request->input('groupe')] ?? null;
        $n = Notification::forUser(Auth::id())->unread()
            ->when($groupe, fn ($q) => $q->whereIn('type', $groupe))
            ->update(['read_at' => now()]);
        return response()->json(['ok' => true, 'count' => $n]);
    }

    /** Vider la boîte des notifications lues (les importantes et les archives sont gardées). */
    public function clearRead()
    {
        $n = Notification::forUser(Auth::id())->reception()->whereNull('important_at')->whereNotNull('read_at')->delete();
        return response()->json(['ok' => true, 'count' => $n]);
    }

    /** Supprimer une notification. */
    public function destroy($id)
    {
        Notification::forUser(Auth::id())->findOrFail($id)->delete();
        return response()->json(['ok' => true]);
    }
}
