<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        // Inclut l'agence du log (utile pour le super_admin qui voit cross-agences)
        $q = ActivityLog::with([
                'user:id,nom,prenom,email',
                'agency:id,name,ref_prefix,logo_url',
            ])
            ->orderByDesc('created_at');

        // Filtre agency_id : seulement pour super_admin sans impersonate
        // (sinon le Global Scope filtre déjà par tenant)
        if ($agencyId = $request->get('agency_id')) {
            $q->where('agency_id', (int) $agencyId);
        }

        if ($userId = $request->get('user_id')) {
            $q->where('user_id', (int) $userId);
        }

        if ($action = $request->get('action')) {
            // « Connexions » montre aussi les essais refusés ; « Téléchargements », les pièces ouvertes
            $q->whereIn('action', ['login' => ['login', 'login_echec'], 'export' => ['export', 'document_ouvert']][$action] ?? [$action]);
        }

        if ($modelType = $request->get('model_type')) {
            $q->where('model_type', $modelType);
        }

        if ($from = $request->get('date_from')) {
            $q->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->get('date_to')) {
            $q->whereDate('created_at', '<=', $to);
        }

        if ($search = $request->get('search')) {
            $q->where(function ($sub) use ($search) {
                $sub->where('description', 'like', "%$search%")
                    ->orWhereHas('user', function ($u) use ($search) {
                        $u->where('nom', 'like', "%$search%")
                          ->orWhere('prenom', 'like', "%$search%");
                    });
            });
        }

        $page = $q->paginate(25);
        // Vue de la plateforme (toutes les agences) : le détail des modifications reste à l'agence
        if (tenant_id() === null) {
            $page->getCollection()->makeHidden('changes');
        }

        return $page;
    }
}
