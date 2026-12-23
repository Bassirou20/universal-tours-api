<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Notification;
use App\Models\SubscriptionPayment;
use App\Mail\AlerteSecuriteMail;
use App\Models\User;
use App\Services\Connexions;
use App\Support\Csv;
use App\Support\MotDePasse;
use App\Services\NotificationService;
use App\Services\SubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Super-Admin Controller : endpoints réservés au super_admin de la plateforme.
 *
 * Sécurité : protégé par middleware role:super_admin dans routes/api.php.
 * Ces endpoints accèdent à TOUTES les agences : les compteurs sont calculés
 * directement en SQL (sans Global Scope de tenant).
 *
 * Deux notions d'argent à ne pas confondre :
 *  - le revenu de la PLATEFORME : abonnements payés par les agences (MRR, encaissé) ;
 *  - le volume traité PAR les agences : paiements de leurs propres clients.
 */
class SuperAdminController extends Controller
{
    private const STATUTS = ['trial', 'active', 'past_due', 'suspended', 'canceled'];
    private const PLANS   = ['trial', 'standard', 'pro', 'premium', 'enterprise'];
    private const ALERTES = ['essai', 'echeance', 'inactive'];

    /** Jours sans connexion au-delà desquels une agence est « inactive ». */
    private const JOURS_INACTIVITE = 30;
    /** Horizon d'alerte avant une fin d'essai ou une échéance. */
    private const JOURS_ALERTE = 7;

    // ─────────────────────────────────────────────────────────────────────────
    // Vue d'ensemble
    // ─────────────────────────────────────────────────────────────────────────

    public function stats(Request $request)
    {
        $parStatut = Agency::query()
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n);

        $mrr = $this->mrr();
        $debutMois = now()->startOfMonth();
        $debutMoisPrec = now()->subMonthNoOverflow()->startOfMonth();

        $encaisseMois = (int) SubscriptionPayment::where('status', SubscriptionPayment::STATUS_PAID)
            ->where('paid_at', '>=', $debutMois)->sum('amount');
        $encaisseMoisPrec = (int) SubscriptionPayment::where('status', SubscriptionPayment::STATUS_PAID)
            ->whereBetween('paid_at', [$debutMoisPrec, $debutMois])->sum('amount');

        // À surveiller : les 5 premières agences de chaque alerte (et le total)
        $aSurveiller = [];
        foreach (self::ALERTES as $alerte) {
            $q = $this->filtrerAlerte($this->avecStats(Agency::query()), $alerte);
            $aSurveiller[$alerte] = [
                'total'    => (clone $q)->toBase()->getCountForPagination(),
                'agences'  => $this->ordonnerAlerte($q, $alerte)->limit(5)->get()
                    ->map(fn (Agency $a) => $this->resume($a))->values(),
            ];
        }

        $recentes = $this->avecStats(Agency::query())->orderByDesc('created_at')->limit(5)->get()
            ->map(fn (Agency $a) => $this->resume($a))->values();

        return response()->json([
            'agences' => [
                'total'          => (int) $parStatut->sum(),
                'par_statut'     => array_merge(array_fill_keys(self::STATUTS, 0), $parStatut->all()),
                'nouvelles_mois' => Agency::where('created_at', '>=', $debutMois)->count(),
                'corbeille'      => Agency::onlyTrashed()->count(),
            ],
            'abonnements' => [
                'mrr'                     => $mrr['mrr'],
                'mrr_a_risque'            => $mrr['a_risque'],
                'payantes'                => $mrr['payantes'],
                'encaisse_mois'           => $encaisseMois,
                'encaisse_mois_precedent' => $encaisseMoisPrec,
                'currency'                => SubscriptionService::currency(),
            ],
            'activite' => [
                'agences_actives_7j' => (int) DB::table('users')
                    ->join('agencies', 'agencies.id', '=', 'users.agency_id')
                    ->whereNull('agencies.deleted_at')
                    ->where('users.last_login_at', '>=', now()->subDays(7))
                    ->distinct()->count('users.agency_id'),
                'utilisateurs'       => (int) DB::table('users')
                    ->join('agencies', 'agencies.id', '=', 'users.agency_id')
                    ->whereNull('agencies.deleted_at')->count(),
                'reservations_mois'  => (int) DB::table('reservations')
                    ->join('agencies', 'agencies.id', '=', 'reservations.agency_id')
                    ->whereNull('agencies.deleted_at')->whereNull('reservations.deleted_at')
                    ->where('reservations.created_at', '>=', $debutMois)->count(),
                'volume_agences_mois' => (float) DB::table('paiements')
                    ->join('agencies', 'agencies.id', '=', 'paiements.agency_id')
                    ->whereNull('agencies.deleted_at')
                    ->where('paiements.statut', 'recu')
                    ->where('paiements.date_paiement', '>=', $debutMois->toDateString())
                    ->sum('paiements.montant'),
            ],
            'a_surveiller' => $aSurveiller,
            'recentes'     => $recentes,
            'series'       => $this->serie12Mois(),
        ]);
    }

    /**
     * Revenu & abonnements de la plateforme.
     */
    public function revenue(Request $request)
    {
        $plans = config('billing.plans', []);
        $mrr = $this->mrr();

        $paye = SubscriptionPayment::where('status', SubscriptionPayment::STATUS_PAID);
        $statut = in_array($request->get('statut'), ['paid', 'pending', 'failed', 'canceled'], true) ? $request->get('statut') : null;

        $payments = SubscriptionPayment::with([
                'agency' => fn ($q) => $q->withTrashed()->select('id', 'name', 'ref_prefix', 'logo_url', 'deleted_at'),
                'initiatedBy:id,nom,prenom',
            ])
            ->when($statut, fn ($q) => $q->where('status', $statut))
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $parFormule = [];
        foreach ($mrr['par_formule'] as $plan => $n) {
            $prix = (int) ($plans[$plan] ?? 0);
            $parFormule[] = ['plan' => $plan, 'agences' => $n, 'prix' => $prix, 'mrr' => $prix * $n];
        }
        usort($parFormule, fn ($a, $b) => $b['mrr'] <=> $a['mrr']);

        return response()->json([
            'mrr'           => $mrr['mrr'],
            'arr'           => $mrr['mrr'] * 12,
            'mrr_a_risque'  => $mrr['a_risque'],
            'active_paying' => $mrr['payantes'],
            'currency'      => SubscriptionService::currency(),
            'par_formule'   => $parFormule,
            'subscription_revenue' => [
                'total'      => (int) (clone $paye)->sum('amount'),
                'this_month' => (int) (clone $paye)->where('paid_at', '>=', now()->startOfMonth())->sum('amount'),
                'last_month' => (int) (clone $paye)->whereBetween('paid_at', [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()])->sum('amount'),
            ],
            'counts' => SubscriptionPayment::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
            'series'   => $this->serie12Mois(),
            'payments' => $payments,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Agences
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Liste paginée des agences avec leurs stats, compteurs par statut et alertes.
     */
    public function listAgencies(Request $request)
    {
        $q = $this->requeteAgences($request);
        $perPage = max(1, min((int) $request->get('per_page', 20), 100));
        $page = $q->paginate($perPage);
        $page->getCollection()->transform(fn (Agency $a) => $this->enrichir($a));

        // Compteurs des puces (hors corbeille ; la recherche s'applique)
        $base = Agency::query();
        $this->appliquerRecherche($base, $request->get('search'));
        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);

        $alertes = [];
        foreach (self::ALERTES as $alerte) {
            $alertes[$alerte] = $this->filtrerAlerte($this->avecStats(clone $base), $alerte)->toBase()->getCountForPagination();
        }
        $corbeille = Agency::onlyTrashed();
        $this->appliquerRecherche($corbeille, $request->get('search'));

        return response()->json(array_merge($page->toArray(), [
            'counts' => array_merge(array_fill_keys(self::STATUTS, 0), $counts->all(), [
                'total'     => (int) $counts->sum(),
                'corbeille' => $corbeille->count(),
            ]),
            'alertes' => $alertes,
        ]));
    }

    /**
     * Détail complet d'une agence (drawer) : stats, alertes, propriétaire,
     * équipe, paiements d'abonnement et activité récente.
     */
    public function showAgency($id)
    {
        $agency = $this->avecStats(Agency::withTrashed())->with('owner:id,nom,prenom,email,last_login_at')->findOrFail($id);
        $this->enrichir($agency);

        $agency->users = User::where('agency_id', $agency->id)
            ->orderByRaw("role = 'owner' desc")
            ->orderByDesc('last_login_at')
            ->get(['id', 'nom', 'prenom', 'email', 'role', 'actif', 'last_login_at', 'created_at']);

        $agency->recent_payments = SubscriptionPayment::where('agency_id', $agency->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get(['id', 'plan', 'amount', 'currency', 'cycle_months', 'provider', 'status', 'paid_at', 'created_at', 'meta']);

        $agency->activite = ActivityLog::withoutGlobalScopes()
            ->where('agency_id', $agency->id)
            ->with('user:id,nom,prenom')
            ->orderByDesc('created_at')
            ->limit(8)
            ->get(['id', 'user_id', 'action', 'description', 'created_at']);

        $agency->limites = [
            'max_users'      => $agency->userLimit(),
            'users_actifs'   => $agency->activeUsersCount(),
            'prix_mensuel'   => SubscriptionService::priceFor($agency->plan),
        ];

        return response()->json($agency);
    }

    /**
     * Export CSV des agences (mêmes filtres que la liste).
     */
    public function exportAgencies(Request $request)
    {
        $agencies = $this->requeteAgences($request)->get()->map(fn (Agency $a) => $this->enrichir($a));

        $columns = [
            'id', 'nom', 'prefixe', 'email_contact', 'telephone',
            'plan', 'statut', 'proprietaire', 'email_proprietaire',
            'utilisateurs', 'clients', 'reservations', 'reservations_30j', 'factures',
            'encaisse_par_agence_xof', 'derniere_connexion', 'fin_essai',
            'abonne_depuis', 'prochaine_echeance', 'alertes', 'cree_le', 'supprimee_le',
        ];

        $filename = 'agences_hironda_' . now()->format('Y-m-d_His') . '.csv';

        $callback = function () use ($agencies, $columns) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 pour qu'Excel lise correctement les accents.
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($out, $columns, ';');

            foreach ($agencies as $a) {
                $owner = $a->owner;
                fputcsv($out, Csv::ligne([
                    $a->id,
                    $a->name,
                    $a->ref_prefix,
                    $a->email_contact,
                    $a->phone,
                    $a->plan,
                    $a->status,
                    $owner ? trim($owner->prenom . ' ' . $owner->nom) : '',
                    $owner?->email ?? '',
                    $a->stats['users_count'],
                    $a->stats['clients_count'],
                    $a->stats['reservations_count'],
                    $a->stats['reservations_30j'],
                    $a->stats['factures_count'],
                    (int) $a->stats['revenue'],
                    $a->stats['last_user_login'] ? Carbon::parse($a->stats['last_user_login'])->format('Y-m-d H:i') : '',
                    optional($a->trial_ends_at)->format('Y-m-d'),
                    optional($a->subscribed_at)->format('Y-m-d'),
                    optional($a->next_billing_at)->format('Y-m-d'),
                    collect($a->alertes)->pluck('label')->implode(' | '),
                    optional($a->created_at)->format('Y-m-d H:i'),
                    optional($a->deleted_at)->format('Y-m-d H:i'),
                ]), ';');
            }

            fclose($out);
        };

        return response()->streamDownload($callback, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Créer une nouvelle agence avec son owner.
     */
    public function createAgency(Request $request)
    {
        $data = $request->validate([
            'name'        => 'required|string|max:255',
            'ref_prefix'  => 'required|string|size:3|alpha|unique:agencies,ref_prefix',
            'plan'        => 'nullable|in:trial,standard,pro,premium,enterprise',
            'status'      => 'nullable|in:trial,active,past_due,suspended,canceled',

            // Owner
            'owner_email'      => ['required', \App\Support\Saisie::EMAIL, 'max:255', 'unique:users,email'],
            'owner_nom'        => 'required|string|max:100',
            'owner_prenom'     => 'required|string|max:100',
            'owner_password'   => ['nullable', 'string', \Illuminate\Validation\Rules\Password::defaults()],

            // Contact agence (optionnel)
            'email_contact'    => ['nullable', \App\Support\Saisie::EMAIL, 'max:255'],
            'phone'            => ['nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE],
            'address'          => 'nullable|string|max:1000',
        ], ['owner_email.unique' => 'Un compte existe déjà avec cette adresse e-mail.']);

        $slug = Str::slug($data['name']);
        $baseSlug = $slug;
        $i = 2;
        while (Agency::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $baseSlug . '-' . $i++;
        }

        $agency = Agency::create([
            'name'          => $data['name'],
            'slug'          => $slug,
            'ref_prefix'    => strtoupper($data['ref_prefix']),
            'email_contact' => $data['email_contact'] ?? null,
            'phone'         => $data['phone'] ?? null,
            'address'       => $data['address'] ?? null,
            'plan'          => $data['plan']   ?? Agency::PLAN_TRIAL,
            'status'        => $data['status'] ?? Agency::STATUS_TRIAL,
            'trial_ends_at' => now()->addDays((int) config('billing.trial_days', 20)),
        ]);

        $password = $data['owner_password'] ?? MotDePasse::provisoire();
        $owner = User::create([
            'agency_id' => $agency->id,
            'nom'       => $data['owner_nom'],
            'prenom'    => $data['owner_prenom'],
            'email'     => $data['owner_email'],
            'password'  => Hash::make($password),
            'role'      => User::ROLE_OWNER,
            'actif'     => true,
            'must_change_password' => true,
        ]);

        $agency->update(['owner_id' => $owner->id]);

        return response()->json([
            'message' => "Agence \"{$agency->name}\" créée avec succès.",
            'agency'  => $agency->fresh(),
            'owner'   => $owner,
            // Renvoyé UNE SEULE FOIS (à transmettre au owner)
            'temp_password' => $password,
        ], 201);
    }

    /**
     * Modifier une agence : coordonnées, formule, statut et dates d'abonnement.
     * Le préfixe n'est pas modifiable (il est dans toutes les références émises).
     */
    public function updateAgency(Request $request, Agency $agency)
    {
        $data = $request->validate([
            'name'            => 'sometimes|required|string|max:255',
            'email_contact'   => ['sometimes', 'nullable', \App\Support\Saisie::EMAIL, 'max:255'],
            'phone'           => ['sometimes', 'nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE],
            'address'         => 'sometimes|nullable|string|max:1000',
            'plan'            => 'sometimes|in:trial,standard,pro,premium,enterprise',
            'status'          => 'sometimes|in:trial,active,past_due,suspended,canceled',
            'trial_ends_at'   => 'sometimes|nullable|date',
            'subscribed_at'   => 'sometimes|nullable|date',
            'next_billing_at' => 'sometimes|nullable|date',
        ]);

        $ancienneFormule = $agency->plan;
        $agency->update($data);

        if (array_key_exists('plan', $data) && $data['plan'] !== $ancienneFormule) {
            SubscriptionService::journal(
                $agency,
                'Formule changée par la plateforme : ' . SubscriptionService::nom($ancienneFormule) . ' → ' . SubscriptionService::nom($data['plan']),
                null,
                null,
                ['formule' => ['avant' => SubscriptionService::nom($ancienneFormule), 'apres' => SubscriptionService::nom($data['plan'])]],
            );
        }

        return response()->json([
            'message' => "Agence \"{$agency->name}\" mise à jour.",
            'agency'  => $agency->fresh(),
        ]);
    }

    /**
     * Extension manuelle d'abonnement (« marquer comme payé »).
     *
     * Le super-admin confirme un paiement reçu hors-ligne (virement, mobile
     * money manuel, geste commercial) : active l'agence et prolonge l'échéance
     * de N mois. Trace un SubscriptionPayment (provider = manual) pour l'audit.
     */
    public function extendSubscription(Request $request, Agency $agency)
    {
        $data = $request->validate([
            'plan'         => 'sometimes|in:standard,pro,premium,enterprise',
            'months'       => 'sometimes|integer|min:1|max:36',
            'amount'       => 'sometimes|nullable|integer|min:0',
            'note'         => 'sometimes|nullable|string|max:500',
        ]);

        $plan   = $data['plan'] ?? ($agency->plan === Agency::PLAN_TRIAL ? Agency::PLAN_STANDARD : $agency->plan);
        $months = (int) ($data['months'] ?? SubscriptionService::cycleMonths());
        $amount = array_key_exists('amount', $data) && $data['amount'] !== null
            ? (int) $data['amount']
            : (SubscriptionService::priceFor($plan) ?? 0) * $months;

        $payment = SubscriptionPayment::create([
            'agency_id'    => $agency->id,
            'plan'         => $plan,
            'amount'       => $amount,
            'currency'     => SubscriptionService::currency(),
            'cycle_months' => $months,
            'provider'     => SubscriptionPayment::PROVIDER_MANUAL,
            'reference'    => 'man_' . now()->format('Ymd') . '_' . Str::lower(Str::random(12)),
            'status'       => SubscriptionPayment::STATUS_PAID,
            'paid_at'      => now(),
            'initiated_by' => $request->user()?->id,
            'meta'         => ['note' => $data['note'] ?? null, 'manual' => true],
        ]);

        $ancienneFormule = $agency->plan;
        SubscriptionService::activate($agency, $plan, $months);

        SubscriptionService::journal(
            $agency,
            'Abonnement prolongé par la plateforme : formule ' . SubscriptionService::nom($plan) . ", {$months} mois, "
                . SubscriptionService::montant($amount) . ' (paiement reçu hors ligne)',
            $payment,
            null,
            $ancienneFormule !== $plan ? ['formule' => ['avant' => SubscriptionService::nom($ancienneFormule), 'apres' => SubscriptionService::nom($plan)]] : null,
        );

        NotificationService::notifyAdmins(
            type:  'subscription_activated',
            title: "Abonnement activé pour {$months} mois",
            body:  'Votre formule ' . SubscriptionService::nom($plan) . " est active jusqu'au " . optional($agency->fresh()->next_billing_at)->format('d/m/Y') . '.',
            url:   '/agency/abonnement',
            data:  ['payment_id' => $payment->id, 'plan' => $plan],
            agencyId: $agency->id,
        );

        $fresh = $agency->fresh();

        return response()->json([
            'message' => "Abonnement de \"{$agency->name}\" prolongé jusqu'au " . optional($fresh->next_billing_at)->format('d/m/Y') . '.',
            'agency'  => $fresh,
            'payment' => $payment,
        ]);
    }

    /**
     * Suspendre / réactiver une agence.
     *
     * La réactivation rend le statut d'avant : une agence en essai revient en
     * essai (et non en « active », ce qui lui donnerait un accès payant gratuit).
     */
    public function toggleSuspension(Request $request, Agency $agency)
    {
        if ($agency->status === Agency::STATUS_SUSPENDED) {
            $newStatus = $agency->plan === Agency::PLAN_TRIAL ? Agency::STATUS_TRIAL : Agency::STATUS_ACTIVE;
        } else {
            $newStatus = Agency::STATUS_SUSPENDED;
        }

        $agency->update(['status' => $newStatus]);

        return response()->json([
            'message' => $newStatus === Agency::STATUS_SUSPENDED
                ? "Agence \"{$agency->name}\" suspendue."
                : "Agence \"{$agency->name}\" réactivée.",
            'agency'  => $agency->fresh(),
        ]);
    }

    /**
     * Mise en corbeille d'une agence (soft delete, restaurable).
     */
    public function destroyAgency(Agency $agency)
    {
        $agency->delete();

        return response()->json([
            'message' => "Agence \"{$agency->name}\" placée dans la corbeille.",
        ]);
    }

    /**
     * Restaurer une agence de la corbeille.
     */
    public function restoreAgency($id)
    {
        $agency = Agency::withTrashed()->findOrFail($id);

        if (! $agency->trashed()) {
            return response()->json([
                'message' => "Cette agence n'est pas dans la corbeille.",
                'agency'  => $agency,
            ]);
        }

        $agency->restore();

        return response()->json([
            'message' => "Agence \"{$agency->name}\" restaurée.",
            'agency'  => $agency->fresh(),
        ]);
    }

    /**
     * Réinitialiser le mot de passe du propriétaire d'une agence (support).
     *
     * Génère un mot de passe temporaire renvoyé UNE SEULE FOIS, et force le
     * changement à la prochaine connexion.
     */
    public function resetOwnerPassword(Agency $agency)
    {
        $owner = $agency->owner_id ? User::find($agency->owner_id) : null;

        if (! $owner) {
            return response()->json([
                'message' => "Cette agence n'a pas de propriétaire défini.",
            ], 422);
        }

        $password = MotDePasse::provisoire();
        $owner->update([
            'password'             => Hash::make($password),
            'must_change_password' => true,
        ]);
        Connexions::couper($owner);
        AlerteSecuriteMail::motDePasse($owner);

        return response()->json([
            'message'       => "Mot de passe réinitialisé pour {$owner->prenom} {$owner->nom}.",
            'owner_email'   => $owner->email,
            'owner_name'    => trim("{$owner->prenom} {$owner->nom}"),
            'temp_password' => $password,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Annonces
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Historique des annonces + nombre de destinataires par audience.
     */
    public function announcements()
    {
        $historique = Notification::withoutGlobalScopes()
            ->where('type', 'platform_announcement')
            ->selectRaw('title, body, url, created_at, count(*) as destinataires, sum(case when read_at is null then 0 else 1 end) as lues, count(distinct agency_id) as agences')
            ->groupBy('title', 'body', 'url', 'created_at')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn ($n) => [
                'title'         => $n->title,
                'body'          => $n->body,
                'url'           => $n->url,
                'created_at'    => $n->created_at,
                'destinataires' => (int) $n->destinataires,
                'lues'          => (int) $n->lues,
                'agences'       => (int) $n->agences,
            ]);

        $compter = function (string $audience) {
            $q = $this->destinataires($audience);
            return [
                'utilisateurs' => (clone $q)->count(),
                'agences'      => (clone $q)->distinct()->count('agency_id'),
            ];
        };

        return response()->json([
            'historique' => $historique,
            'audience'   => [
                'admins' => $compter('admins'),
                'all'    => $compter('all'),
                'emails' => $this->destinatairesEmail()->count(),
            ],
        ]);
    }

    /**
     * Diffuse une annonce plateforme aux agences (hors corbeille).
     *
     * - Notification in-app pour l'audience choisie (tous les users, ou
     *   seulement owner+admin).
     * - Email optionnel aux owners de chaque agence (un par agence, pas de spam).
     */
    public function announce(Request $request)
    {
        $data = $request->validate([
            'title'     => 'required|string|max:150',
            'body'      => 'required|string|max:5000',
            'audience'  => 'sometimes|in:all,admins',
            'url'       => 'sometimes|nullable|string|max:255',
            'cta_label' => 'sometimes|nullable|string|max:50',
            'send_email'=> 'sometimes|boolean',
        ]);

        $audience  = $data['audience'] ?? 'admins';
        $url       = $data['url'] ?? null;
        $sendEmail = (bool) ($data['send_email'] ?? false);

        $notified = NotificationService::broadcastToAllAgencies(
            type: 'platform_announcement',
            title: $data['title'],
            body: Str::limit(strip_tags($data['body']), 280),
            url: $url,
            audience: $audience,
        );

        $adresses = $sendEmail ? $this->destinatairesEmail()->pluck('email')->filter()->unique()->values() : collect();

        // Les e-mails partent une fois la réponse donnée : le super-admin n'attend pas l'envoi,
        // adresse par adresse, à toutes les agences. Le bilan arrive ensuite en notification.
        if ($adresses->isNotEmpty()) {
            $titre = $data['title'];
            $corps = $data['body'];
            $bouton = $data['cta_label'] ?? null;
            defer(function () use ($adresses, $titre, $corps, $url, $bouton) {
                @set_time_limit(600);
                $envoyes = 0;
                $echecs = 0;
                foreach ($adresses as $email) {
                    try {
                        Mail::to($email)->send(new \App\Mail\PlatformAnnouncementMail($titre, $corps, $url, $bouton));
                        $envoyes++;
                    } catch (\Throwable $e) {
                        $echecs++;
                        Log::warning('PlatformAnnouncementMail failed', ['email' => $email, 'error' => $e->getMessage()]);
                    }
                }
                NotificationService::notifySuperAdmins(
                    type:  'annonce_envoyee',
                    title: "Annonce « {$titre} » : " . NotificationService::pluriel($envoyes, 'e-mail') . ' envoyé' . ($envoyes > 1 ? 's' : '')
                        . ($echecs ? ', ' . $echecs . ' en échec' : ''),
                    body:  $echecs
                        ? "Chaque adresse en échec est notée avec la raison donnée par le service d'envoi dans le journal du serveur (« PlatformAnnouncementMail failed »)."
                        : null,
                    url:   '/super-admin/announcements',
                );
            });
        }

        return response()->json([
            'message'  => "Annonce diffusée à {$notified} utilisateur(s)"
                . ($adresses->isNotEmpty()
                    ? ". E-mails en cours d'envoi à {$adresses->count()} adresse(s) : le bilan arrivera dans vos notifications."
                    : '.'),
            'notified' => $notified,
            'emails_a_envoyer' => $adresses->count(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Outils internes
    // ─────────────────────────────────────────────────────────────────────────

    /** Requête de liste : filtres, recherche, alerte, tri, stats. */
    private function requeteAgences(Request $request): Builder
    {
        $q = Agency::query();

        $trashed = $request->get('trashed');
        if ($trashed === 'only') {
            $q->onlyTrashed();
        } elseif ($trashed === 'with') {
            $q->withTrashed();
        }

        if (in_array($request->get('status'), self::STATUTS, true)) {
            $q->where('status', $request->get('status'));
        }
        if (in_array($request->get('plan'), self::PLANS, true)) {
            $q->where('plan', $request->get('plan'));
        }
        $this->appliquerRecherche($q, $request->get('search'));

        $this->avecStats($q);

        $alerte = $request->get('alerte');
        if (in_array($alerte, self::ALERTES, true)) {
            $this->filtrerAlerte($q, $alerte);
        }

        $q->with('owner:id,nom,prenom,email,last_login_at');

        switch ($request->get('tri')) {
            case 'nom':
                $q->orderBy('name');
                break;
            case 'echeance':
                // Prochaine date importante : fin d'essai ou échéance ; sans date en dernier
                $q->orderByRaw("coalesce(case when status = 'trial' then trial_ends_at else next_billing_at end, '9999-12-31') asc");
                break;
            case 'activite':
                $q->orderByRaw('last_user_login is null')->orderByDesc('last_user_login');
                break;
            default:
                if (in_array($alerte, self::ALERTES, true)) {
                    $this->ordonnerAlerte($q, $alerte);
                } else {
                    $q->orderByDesc('created_at');
                }
        }

        return $q;
    }

    private function appliquerRecherche(Builder $q, $search): void
    {
        $s = trim((string) $search);
        if ($s === '') {
            return;
        }
        $q->where(function ($w) use ($s) {
            $w->where('agencies.name', 'like', "%{$s}%")
              ->orWhere('agencies.slug', 'like', "%{$s}%")
              ->orWhere('agencies.ref_prefix', 'like', "%{$s}%")
              ->orWhere('agencies.email_contact', 'like', "%{$s}%")
              ->orWhere('agencies.phone', 'like', "%{$s}%")
              ->orWhereIn('agencies.id', User::query()->select('agency_id')->whereNotNull('agency_id')
                  ->where(fn ($u) => $u->where('email', 'like', "%{$s}%")
                      ->orWhere(DB::raw("concat(coalesce(prenom,''),' ',coalesce(nom,''))"), 'like', "%{$s}%")));
        });
    }

    /** Compteurs par agence en sous-requêtes (une seule requête pour toute la page). */
    private function avecStats(Builder $q): Builder
    {
        $compte = fn (string $table, bool $soft = false) => DB::table($table)
            ->selectRaw('count(*)')
            ->whereColumn("{$table}.agency_id", 'agencies.id')
            ->when($soft, fn ($s) => $s->whereNull("{$table}.deleted_at"));

        if (! $q->getQuery()->columns) {
            $q->select('agencies.*');
        }

        return $q
            ->selectSub($compte('users'), 'users_count')
            ->selectSub($compte('clients', true), 'clients_count')
            ->selectSub($compte('reservations', true), 'reservations_count')
            ->selectSub($compte('reservations', true)->where('reservations.created_at', '>=', now()->subDays(30)), 'reservations_30j')
            ->selectSub($compte('factures'), 'factures_count')
            ->selectSub(DB::table('paiements')->selectRaw('coalesce(sum(montant),0)')
                ->whereColumn('paiements.agency_id', 'agencies.id')->where('paiements.statut', 'recu'), 'revenue')
            ->selectSub(DB::table('users')->selectRaw('max(last_login_at)')
                ->whereColumn('users.agency_id', 'agencies.id'), 'last_user_login');
    }

    /** Restreint la requête (avec stats) aux agences concernées par une alerte. */
    private function filtrerAlerte(Builder $q, string $alerte): Builder
    {
        $horizon = now()->addDays(self::JOURS_ALERTE);

        return match ($alerte) {
            'essai' => $q->where('status', Agency::STATUS_TRIAL)
                ->whereNotNull('trial_ends_at')->where('trial_ends_at', '<=', $horizon),
            'echeance' => $q->whereIn('status', [Agency::STATUS_ACTIVE, Agency::STATUS_PAST_DUE])
                ->where('plan', '!=', Agency::PLAN_TRIAL)
                ->where(fn ($w) => $w->whereNull('next_billing_at')->orWhere('next_billing_at', '<=', $horizon)),
            'inactive' => $q->whereNotIn('status', [Agency::STATUS_SUSPENDED, Agency::STATUS_CANCELED])
                ->where('agencies.created_at', '<=', now()->subDays(self::JOURS_INACTIVITE))
                ->whereNotExists(fn ($s) => $s->from('users')->whereColumn('users.agency_id', 'agencies.id')
                    ->where('users.last_login_at', '>=', now()->subDays(self::JOURS_INACTIVITE))),
            default => $q,
        };
    }

    private function ordonnerAlerte(Builder $q, string $alerte): Builder
    {
        return match ($alerte) {
            'essai'    => $q->orderBy('trial_ends_at'),
            'echeance' => $q->orderByRaw('next_billing_at is not null')->orderBy('next_billing_at'),
            'inactive' => $q->orderByRaw('last_user_login is not null')->orderBy('last_user_login'),
            default    => $q,
        };
    }

    /** Regroupe les compteurs dans `stats` et calcule les alertes. */
    private function enrichir(Agency $a): Agency
    {
        $a->stats = [
            'users_count'        => (int) $a->users_count,
            'clients_count'      => (int) $a->clients_count,
            'reservations_count' => (int) $a->reservations_count,
            'reservations_30j'   => (int) $a->reservations_30j,
            'factures_count'     => (int) $a->factures_count,
            'revenue'            => (float) $a->revenue,
            'last_user_login'    => $a->last_user_login ? Carbon::parse($a->last_user_login)->toIso8601String() : null,
        ];
        $a->alertes = $this->alertes($a);
        $a->makeHidden(['users_count', 'clients_count', 'reservations_count', 'reservations_30j', 'factures_count', 'revenue', 'last_user_login']);
        return $a;
    }

    /** Ce qui demande une action du support pour cette agence. */
    private function alertes(Agency $a): array
    {
        if ($a->trashed()) {
            return [];
        }
        $out = [];
        $jours = fn (Carbon $d) => (int) abs(now()->startOfDay()->diffInDays($d->copy()->startOfDay()));

        if ($a->status === Agency::STATUS_TRIAL && $a->trial_ends_at) {
            if ($a->trial_ends_at->isPast()) {
                $out[] = ['code' => 'essai_expire', 'tone' => 'danger', 'label' => 'Essai terminé depuis ' . $this->duree($jours($a->trial_ends_at))];
            } elseif ($a->trial_ends_at->lte(now()->addDays(self::JOURS_ALERTE))) {
                $n = $jours($a->trial_ends_at);
                $out[] = ['code' => 'essai_fin', 'tone' => 'warning', 'label' => $n === 0 ? "Essai : se termine aujourd'hui" : 'Essai : se termine dans ' . $this->duree($n)];
            }
        }

        if (in_array($a->status, [Agency::STATUS_ACTIVE, Agency::STATUS_PAST_DUE], true) && $a->plan !== Agency::PLAN_TRIAL) {
            if (! $a->next_billing_at) {
                $out[] = ['code' => 'sans_echeance', 'tone' => 'warning', 'label' => 'Aucune échéance enregistrée'];
            } elseif ($a->next_billing_at->isPast()) {
                $out[] = ['code' => 'echeance_depassee', 'tone' => 'danger', 'label' => 'Échéance dépassée depuis ' . $this->duree($jours($a->next_billing_at))];
            } elseif ($a->next_billing_at->lte(now()->addDays(self::JOURS_ALERTE))) {
                $out[] = ['code' => 'echeance_proche', 'tone' => 'warning', 'label' => 'Échéance dans ' . $this->duree($jours($a->next_billing_at))];
            }
        }

        if (! in_array($a->status, [Agency::STATUS_SUSPENDED, Agency::STATUS_CANCELED], true)
            && $a->created_at && $a->created_at->lte(now()->subDays(self::JOURS_INACTIVITE))) {
            $derniere = $a->stats['last_user_login'] ?? null;
            if (! $derniere) {
                $out[] = ['code' => 'inactive', 'tone' => 'neutral', 'label' => 'Aucune connexion'];
            } elseif (Carbon::parse($derniere)->lt(now()->subDays(self::JOURS_INACTIVITE))) {
                $out[] = ['code' => 'inactive', 'tone' => 'neutral', 'label' => 'Sans connexion depuis ' . $this->duree($jours(Carbon::parse($derniere)))];
            }
        }

        return $out;
    }

    private function duree(int $jours): string
    {
        if ($jours >= 60) {
            return intdiv($jours, 30) . ' mois';
        }
        return $jours . ' jour' . ($jours > 1 ? 's' : '');
    }

    /** Résumé d'agence pour les listes de la vue d'ensemble. */
    private function resume(Agency $a): array
    {
        $this->enrichir($a);
        return [
            'id'              => $a->id,
            'name'            => $a->name,
            'ref_prefix'      => $a->ref_prefix,
            'logo_url'        => $a->logo_url,
            'plan'            => $a->plan,
            'status'          => $a->status,
            'created_at'      => $a->created_at,
            'trial_ends_at'   => $a->trial_ends_at,
            'next_billing_at' => $a->next_billing_at,
            'last_user_login' => $a->stats['last_user_login'],
            'alertes'         => $a->alertes,
        ];
    }

    /**
     * MRR : formules payantes des agences actives dont l'abonnement est à jour
     * (échéance non dépassée au-delà de la période de grâce). Les abonnements
     * échus ou sans échéance sont comptés à part, « à risque ».
     */
    private function mrr(): array
    {
        $plans = config('billing.plans', []);
        $payants = array_keys(array_filter($plans, fn ($p) => $p !== null));
        $limite = now()->subDays((int) config('billing.grace_days', 7));

        $agences = Agency::whereIn('status', [Agency::STATUS_ACTIVE, Agency::STATUS_PAST_DUE])
            ->whereIn('plan', $payants)
            ->get(['id', 'plan', 'status', 'next_billing_at']);

        $mrr = 0;
        $risque = 0;
        $parFormule = [];
        foreach ($agences as $a) {
            $prix = (int) ($plans[$a->plan] ?? 0);
            $aJour = $a->status === Agency::STATUS_ACTIVE && $a->next_billing_at && $a->next_billing_at->gte($limite);
            if ($aJour) {
                $mrr += $prix;
                $parFormule[$a->plan] = ($parFormule[$a->plan] ?? 0) + 1;
            } else {
                $risque += $prix;
            }
        }

        return [
            'mrr'         => $mrr,
            'a_risque'    => $risque,
            'payantes'    => array_sum($parFormule),
            'par_formule' => $parFormule,
        ];
    }

    /** 12 derniers mois : nouvelles agences et revenu d'abonnement (2 requêtes). */
    private function serie12Mois(): array
    {
        $debut = now()->startOfMonth()->subMonths(11);

        $agences = Agency::withTrashed()->where('created_at', '>=', $debut)
            ->selectRaw("date_format(created_at, '%Y-%m') as m, count(*) as n")
            ->groupBy('m')->pluck('n', 'm');
        $revenu = SubscriptionPayment::where('status', SubscriptionPayment::STATUS_PAID)
            ->where('paid_at', '>=', $debut)
            ->selectRaw("date_format(paid_at, '%Y-%m') as m, sum(amount) as total")
            ->groupBy('m')->pluck('total', 'm');

        $serie = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $debut->copy()->addMonths($i);
            $k = $m->format('Y-m');
            $serie[] = [
                'month'        => $k,
                'label'        => $m->locale('fr')->isoFormat('MMM YY'),
                'new_agencies' => (int) ($agences[$k] ?? 0),
                'sub_revenue'  => (int) ($revenu[$k] ?? 0),
            ];
        }
        return $serie;
    }

    /** Utilisateurs destinataires d'une annonce (agences hors corbeille, comptes actifs). */
    private function destinataires(string $audience)
    {
        return User::query()
            ->whereNotNull('agency_id')
            ->where('role', '!=', User::ROLE_SUPER_ADMIN)
            ->where('actif', 1)
            ->whereHas('agency')
            ->when($audience === 'admins', fn ($q) => $q->whereIn('role', [User::ROLE_OWNER, User::ROLE_ADMIN]));
    }

    private function destinatairesEmail()
    {
        return User::query()
            ->whereNotNull('agency_id')
            ->where('role', User::ROLE_OWNER)
            ->where('actif', 1)
            ->whereHas('agency')
            ->whereNotNull('email');
    }
}
