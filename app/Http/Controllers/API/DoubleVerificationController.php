<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\AlerteSecuriteMail;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\DoubleVerification;
use App\Support\MotDePasse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Double vérification de son propre compte : l'activer, la retirer, refaire ses codes de secours. */
class DoubleVerificationController extends Controller
{
    public function show(Request $request)
    {
        $u = $request->user();
        $active = DoubleVerification::active($u);

        return response()->json([
            'active' => $active,
            'depuis' => $active ? $u->double_active_le : null,
            'codes_restants' => $active ? count((array) $u->double_codes) : 0,
        ]);
    }

    /** Mot de passe confirmé : le QR code à scanner. Rien n'est encore actif. */
    public function preparer(Request $request)
    {
        $u = $request->user();
        abort_if(DoubleVerification::active($u), 422, 'La double vérification est déjà activée.');
        MotDePasse::confirmer($u, $request->input('current_password'));

        return response()->json(DoubleVerification::preparer($u));
    }

    /** Premier code de l'application : la protection s'active. */
    public function confirmer(Request $request)
    {
        $u = $request->user();
        abort_if(DoubleVerification::active($u), 422, 'La double vérification est déjà activée.');
        $request->validate(['code' => 'required|string|max:30'], ['code.required' => 'Saisissez le code à 6 chiffres.']);
        $cle = 'double:' . $u->id;
        abort_if(RateLimiter::tooManyAttempts($cle, 5), 429, "Trop d'essais. Réessayez dans quelques minutes.");
        $codes = DoubleVerification::confirmer($u, (string) $request->input('code'));
        if (! $codes) {
            RateLimiter::hit($cle, 15 * 60);

            return response()->json(['message' => "Ce code n'est pas le bon. Vérifiez l'heure de votre téléphone, puis saisissez le code affiché."], 422);
        }
        RateLimiter::clear($cle);
        ActivityLog::record('double_activee', "Double vérification activée par {$u->prenom} {$u->nom}");
        AlerteSecuriteMail::double($u, true);

        return response()->json(['codes' => $codes]);
    }

    public function codes(Request $request)
    {
        $u = $request->user();
        abort_unless(DoubleVerification::active($u), 422, "La double vérification n'est pas activée.");
        MotDePasse::confirmer($u, $request->input('current_password'));

        return response()->json(['codes' => DoubleVerification::nouveauxCodes($u)]);
    }

    public function destroy(Request $request)
    {
        $u = $request->user();
        MotDePasse::confirmer($u, $request->input('current_password'));
        if (DoubleVerification::active($u)) {
            DoubleVerification::retirer($u);
            ActivityLog::record('double_retiree', "Double vérification retirée par {$u->prenom} {$u->nom}");
            AlerteSecuriteMail::double($u, false);
        }

        return response()->noContent();
    }

    /** Téléphone perdu et plus de codes : un responsable retire la protection d'un membre de son équipe. */
    public function retirerMembre(Request $request, User $user)
    {
        abort_unless(tenant_id() !== null && (int) $user->agency_id === tenant_id(), 404);
        abort_if($user->id === $request->user()->id, 422, 'Utilisez votre profil pour votre propre compte.');
        abort_if($user->role === User::ROLE_OWNER && ! is_super_admin(), 403, 'Seul le support peut retirer la double vérification du propriétaire.');
        if (DoubleVerification::active($user)) {
            DoubleVerification::retirer($user);
            ActivityLog::record('double_retiree', "Double vérification de {$user->prenom} {$user->nom} retirée", $user);
            AlerteSecuriteMail::double($user, false);
        }

        return response()->noContent();
    }
}
