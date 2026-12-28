<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\ActivityLog;
use App\Support\CachetImage;
use App\Support\CotationReglages;
use App\Support\TacheReglages;
use App\Support\VoyageReglages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gestion de l'agence courante (settings, branding, etc.).
 *
 * Toutes les routes sont admin-only (owner / admin / super_admin)
 * appliqué via le middleware role: dans routes/api.php.
 */
class AgencyController extends Controller
{
    /**
     * GET /api/agency/me
     * Retourne les détails complets de l'agence courante.
     */
    public function show(Request $request)
    {
        $agency = $this->currentAgency();
        if (! $agency) {
            return response()->json(['message' => 'Aucune agence associée.'], 404);
        }

        // On enrichit la réponse avec l'état de l'essai (consommé par le bandeau
        // d'expiration côté frontend) sans casser le contrat existant.
        //
        // `plan_limits` expose les limites de la formule courante au frontend :
        //  - modules     → masquer/afficher les liens premium (Fournisseurs, Dépenses) ;
        //  - max_users / current_users / can_add_user → désactiver le bouton
        //    « Ajouter un utilisateur » + afficher la jauge de sièges.
        return response()->json(array_merge($agency->toArray(), [
            'is_trial'           => $agency->isTrial(),
            'is_trial_expired'   => $agency->isTrialExpired(),
            // Abonnement payant échu au-delà de la grâce → lecture seule (cf EnsureSubscriptionActive)
            'is_subscription_expired' => $agency->isPaidAccessExpired(),
            'days_left_in_trial' => $agency->daysLeftInTrial(),
            'has_cachet'         => filled($agency->cachet_path),
            'cotation_reglages'  => CotationReglages::pour($agency),
            'tache_reglages'     => TacheReglages::pour($agency),
            'voyage_reglages'    => VoyageReglages::pour($agency),
            'plan_limits'        => [
                'max_users'     => $agency->userLimit(),
                'current_users' => $agency->activeUsersCount(),
                'can_add_user'  => $agency->canAddUser(),
                'modules'       => $agency->planModules(),
            ],
        ]));
    }

    /**
     * PATCH /api/agency/me
     * Met à jour les settings de l'agence (sauf le slug, plan, status — réservés au super_admin).
     */
    public function update(Request $request)
    {
        $agency = $this->currentAgency();
        if (! $agency) {
            return response()->json(['message' => 'Aucune agence associée.'], 404);
        }

        $data = $request->validate([
            'name'           => 'sometimes|required|string|max:255',
            'ref_prefix'     => [
                'sometimes', 'required', 'string', 'size:3', 'alpha',
                Rule::unique('agencies', 'ref_prefix')->ignore($agency->id),
            ],
            'email_contact'  => ['sometimes', 'nullable', \App\Support\Saisie::EMAIL, 'max:255'],
            'phone'          => ['sometimes', 'nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE],
            'address'        => 'sometimes|nullable|string|max:1000',
            'invoice_footer' => 'sometimes|nullable|string|max:2000',
            'legal_mentions'    => 'sometimes|nullable|string|max:255',
            'paiement_mobile'   => 'sometimes|nullable|string|max:150',
            'paiement_virement' => 'sometimes|nullable|string|max:255',
            'paiement_especes'  => 'sometimes|nullable|string|max:255',
            'paiement_whatsapp' => 'sometimes|nullable|string|max:150',
            'facture_afficher_statut' => 'sometimes|boolean',
            'tva_active'        => 'sometimes|boolean',
            'tva_taux'          => 'sometimes|numeric|min:0.01|max:50',
            // À qui la TVA est reversée (le Trésor public si rien n'est choisi)
            'tva_fournisseur_id' => ['sometimes', 'nullable', 'integer', \Illuminate\Validation\Rule::exists('fournisseurs', 'id')->where('agency_id', $agency->id)],
            'timezone'       => 'sometimes|required|string|max:50',
            'currency'       => 'sometimes|required|string|size:3',
            'language'       => 'sometimes|required|string|size:2',
            'primary_color'  => [
                'sometimes', 'required', 'string', 'size:7',
                'regex:/^#[0-9A-Fa-f]{6}$/',
            ],
        ] + CotationReglages::regles() + VoyageReglages::regles() + TacheReglages::regles(), [
            'tache_reglages.*.jours.*' => 'Tâches : indiquez un nombre de jours entre 0 et 60.',
            'voyage_reglages.categories.min' => 'Voyages : gardez au moins une catégorie.',
            'voyage_reglages.delai_heures.*' => 'Voyages : indiquez un délai entre 0 et 720 heures.',
            'tva_taux.*' => 'TVA : indiquez un taux entre 0,01 et 50 %.',
            'tva_fournisseur_id.*' => 'TVA : choisissez un fournisseur de votre agence.',
            'cotation_reglages.*.numeric' => 'Devis : indiquez un nombre.',
            'cotation_reglages.*.min'     => 'Devis : la valeur est trop petite.',
            'cotation_reglages.*.max'     => 'Devis : la valeur est trop grande.',
            'ref_prefix.size'      => 'Le préfixe doit faire exactement 3 lettres.',
            'ref_prefix.alpha'     => 'Le préfixe ne doit contenir que des lettres.',
            'ref_prefix.unique'    => 'Ce préfixe est déjà utilisé par une autre agence.',
            'primary_color.regex'  => 'La couleur doit être au format hex (#RRGGBB).',
        ]);

        // Une marge au-delà de 500 % est une erreur de saisie (un montant mis en %)
        if (isset($data['cotation_reglages'])) {
            $r = $data['cotation_reglages'];
            abort_if($r['gain_mode'] === 'pct' && (float) $r['gain_valeur'] > 500, 422, 'Devis : le pourcentage de gain ne peut pas dépasser 500 %.');
            $data['cotation_reglages'] = CotationReglages::pour($agency->replicate()->forceFill(['cotation_reglages' => $r]));
        }

        if (isset($data['tache_reglages'])) {
            $data['tache_reglages'] = TacheReglages::pour($agency->replicate()->forceFill(['tache_reglages' => $data['tache_reglages'] + TacheReglages::pour($agency)]));
        }

        if (isset($data['voyage_reglages'])) {
            $data['voyage_reglages'] = VoyageReglages::pour($agency->replicate()->forceFill(['voyage_reglages' => $data['voyage_reglages']]));
        }

        // Forcer en majuscules pour ref_prefix
        if (isset($data['ref_prefix'])) {
            $data['ref_prefix'] = strtoupper($data['ref_prefix']);
        }
        // Et en majuscules aussi pour la couleur
        if (isset($data['primary_color'])) {
            $data['primary_color'] = strtoupper($data['primary_color']);
        }

        $agency->update($data);

        // Seulement ce qui a vraiment changé (le formulaire envoie tous les champs)
        $changes = array_intersect_key($data, $agency->getChanges());
        if ($changes) {
            ActivityLog::record(
                'agency_update',
                "Mise à jour des paramètres de l'agence : " . implode(', ', array_keys($changes)),
                $agency,
                $changes
            );
        }

        return response()->json($agency->fresh());
    }

    /**
     * POST /api/agency/me/logo
     * Upload du logo de l'agence (max 2 Mo, formats: png/jpg/jpeg/webp/svg).
     */
    public function uploadLogo(Request $request)
    {
        $agency = $this->currentAgency();
        if (! $agency) {
            return response()->json(['message' => 'Aucune agence associée.'], 404);
        }

        $request->validate([
            // Pas de SVG : il peut contenir du code
            'logo' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:2048',
        ], [
            'logo.image' => 'Le fichier doit être une image.',
            'logo.mimes' => 'Formats acceptés : PNG, JPG ou WebP.',
            'logo.mimetypes' => 'Formats acceptés : PNG, JPG ou WebP.',
            'logo.max'   => 'Le logo ne doit pas dépasser 2 Mo.',
        ]);

        // Supprimer l'ancien logo s'il existait
        if ($agency->logo_url) {
            $oldPath = $this->urlToStoragePath($agency->logo_url);
            if ($oldPath && Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        // Nom unique : agency-{id}-{timestamp}.{ext}
        // Extension tirée du contenu réel, jamais du nom choisi par l'utilisateur (une « image.html » serait une page piégée)
        $ext = $request->file('logo')->extension();
        $filename = sprintf('agency-%d-%s.%s', $agency->id, now()->timestamp, $ext);

        $path = $request->file('logo')->storeAs('agency-logos', $filename, 'public');
        $url  = Storage::disk('public')->url($path);

        $agency->update(['logo_url' => $url]);

        ActivityLog::record(
            'agency_logo_upload',
            "Logo de l'agence mis à jour",
            $agency
        );

        return response()->json([
            'message'  => 'Logo mis à jour avec succès.',
            'logo_url' => $url,
            'agency'   => $agency->fresh(),
        ]);
    }

    /**
     * DELETE /api/agency/me/logo
     * Supprime le logo de l'agence (retour au logo par défaut).
     */
    public function deleteLogo(Request $request)
    {
        $agency = $this->currentAgency();
        if (! $agency) {
            return response()->json(['message' => 'Aucune agence associée.'], 404);
        }

        if ($agency->logo_url) {
            $oldPath = $this->urlToStoragePath($agency->logo_url);
            if ($oldPath && Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        $agency->update(['logo_url' => null]);

        ActivityLog::record(
            'agency_logo_delete',
            "Logo de l'agence supprimé",
            $agency
        );

        return response()->json([
            'message' => 'Logo supprimé avec succès.',
            'agency'  => $agency->fresh(),
        ]);
    }

    /**
     * POST /api/agency/me/cachet
     * Photo ou scan du cachet signé, sur une feuille blanche (5 Mo au plus).
     * Le papier est rendu transparent (CachetImage) et le fichier est rangé
     * hors du dossier public : personne ne peut le télécharger par une adresse.
     */
    public function uploadCachet(Request $request)
    {
        $agency = $this->currentAgency();
        if (! $agency) {
            return response()->json(['message' => 'Aucune agence associée.'], 404);
        }

        $request->validate([
            'cachet' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:5120',
        ], [
            'cachet.required'  => 'Choisissez la photo du cachet.',
            'cachet.mimes'     => 'Formats acceptés : PNG, JPG ou WebP.',
            'cachet.mimetypes' => 'Formats acceptés : PNG, JPG ou WebP.',
            'cachet.max'       => 'La photo ne doit pas dépasser 5 Mo.',
        ]);

        try {
            $png = CachetImage::preparer($request->file('cachet')->getRealPath());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['cachet' => $e->getMessage()]);
        }

        $disque = Storage::disk('local');
        $ancien = $agency->cachet_path;
        $chemin = sprintf('agency-cachets/agency-%d-%s.png', $agency->id, Str::random(20));
        $disque->put($chemin, $png);
        $agency->forceFill(['cachet_path' => $chemin])->save();
        if ($ancien && $ancien !== $chemin) {
            $disque->delete($ancien);
        }

        ActivityLog::record('agency_cachet_upload', "Cachet et signature de l'agence mis à jour", $agency);

        return response()->json(['message' => 'Cachet enregistré.', 'has_cachet' => true]);
    }

    /**
     * GET /api/agency/me/cachet
     * L'image du cachet, pour l'aperçu dans les paramètres (administrateurs seulement).
     */
    public function showCachet()
    {
        $chemin = $this->currentAgency()?->cachetFilePath();
        if (! $chemin) {
            return response()->json(['message' => 'Aucun cachet enregistré.'], 404);
        }

        return response()->file($chemin, [
            'Content-Type'  => 'image/png',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * DELETE /api/agency/me/cachet
     * Retire le cachet : les documents retrouvent leur case « Cachet et signature » vide.
     */
    public function deleteCachet()
    {
        $agency = $this->currentAgency();
        if (! $agency) {
            return response()->json(['message' => 'Aucune agence associée.'], 404);
        }

        if ($agency->cachet_path) {
            Storage::disk('local')->delete($agency->cachet_path);
            $agency->forceFill(['cachet_path' => null])->save();
            ActivityLog::record('agency_cachet_delete', "Cachet et signature de l'agence retirés", $agency);
        }

        return response()->json(['message' => 'Cachet retiré.', 'has_cachet' => false]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Récupère l'agence courante depuis le contexte tenant.
     * Pour un super_admin sans tenant, retourne null (il doit sélectionner une agence).
     */
    private function currentAgency(): ?Agency
    {
        return current_agency();
    }

    /**
     * Convertit une URL publique de logo en path storage (pour suppression).
     * Ex: "http://localhost:8000/storage/agency-logos/agency-1-xxx.png"
     *  → "agency-logos/agency-1-xxx.png"
     */
    private function urlToStoragePath(string $url): ?string
    {
        // Cherche "/storage/" dans l'URL et prend ce qui suit
        if (preg_match('#/storage/(.+)$#', $url, $m)) {
            return $m[1];
        }
        return null;
    }
}
