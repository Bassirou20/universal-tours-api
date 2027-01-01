<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Produit;
use App\Models\Voyage;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Service centralisé d'inscription d'une nouvelle agence.
 *
 * Effectue toutes les opérations en transaction :
 *   1. Création de l'agence (status=trial, durée : config billing.trial_days)
 *   2. Création du user owner
 *   3. Génération du token de vérification email
 *   4. Création de données de démo (clients, produit, réservation)
 *   5. Définit le contexte tenant pour la session courante
 *
 * Renvoie un tableau avec [agency, user, verification_token].
 */
class SignupService
{
    /**
     * @param array $data {
     *   agency_name: string,
     *   ref_prefix: ?string,        // si null, généré automatiquement à partir du nom
     *   phone: ?string,
     *   address: ?string,
     *   country: ?string,
     *   owner_email: string,
     *   owner_prenom: string,
     *   owner_nom: string,
     *   owner_password: string,
     * }
     * @return array{agency: Agency, user: User, verification_token: string}
     */
    public function signup(array $data): array
    {
        return DB::transaction(function () use ($data) {
            // 1. Générer le slug unique de l'agence
            $slug = $this->generateUniqueSlug($data['agency_name']);

            // 2. Résoudre le préfixe : fourni ou auto-généré
            $prefix = ! empty($data['ref_prefix'])
                ? strtoupper($data['ref_prefix'])
                : $this->generateUniquePrefix($data['agency_name']);

            // 3. Créer l'agence avec son essai gratuit (config billing.trial_days)
            $agency = Agency::create([
                'name'          => $data['agency_name'],
                'slug'          => $slug,
                'ref_prefix'    => $prefix,
                'email_contact' => $data['owner_email'],
                'phone'         => $data['phone'] ?? null,
                'address'       => $data['address'] ?? null,
                'plan'          => Agency::PLAN_TRIAL,
                'status'        => Agency::STATUS_TRIAL,
                'trial_ends_at' => now()->addDays((int) config('billing.trial_days', 20)),
                'currency'      => 'XOF',
                'language'      => 'fr',
                'timezone'      => 'Africa/Dakar',
                'primary_color' => '#052468',
            ]);

            // 4. Générer le token de vérification d'email
            $verificationToken = Str::random(48);

            // 5. Créer le user owner
            $user = User::create([
                'agency_id'                => $agency->id,
                'nom'                      => $data['owner_nom'],
                'prenom'                   => $data['owner_prenom'],
                'email'                    => $data['owner_email'],
                'password'                 => Hash::make($data['owner_password']),
                'role'                     => User::ROLE_OWNER,
                'actif'                    => true,
                'must_change_password'     => false,
                'email_verification_token' => $verificationToken,
                // email_verified_at reste null jusqu'au clic dans l'email
            ]);
            $user->forceFill(['email_verification_envoye_le' => now()])->save();

            // 5bis. Inscription avec Google : compte relié, email déjà confirmé par Google
            if (! empty($data['google_id'])) {
                $user->forceFill(['google_id' => $data['google_id'], 'email_verified_at' => now()])->save();
            }

            // 6. Lier le user comme owner de l'agence
            $agency->update(['owner_id' => $user->id]);

            // 7. Définir le tenant context pour la suite de la session (création démo)
            Tenant::set($agency->id, false);

            // 8. Créer des données de démo (peuplement)
            $this->seedDemoData($agency);

            return [
                'agency'             => $agency->fresh(),
                'user'               => $user->fresh(),
                'verification_token' => $verificationToken,
            ];
        });
    }

    /**
     * Vérifie si un email est libre dans le système.
     */
    public function isEmailAvailable(string $email): bool
    {
        return ! User::where('email', $email)->exists();
    }

    /**
     * Vérifie si un préfixe est libre.
     */
    public function isPrefixAvailable(string $prefix): bool
    {
        // withTrashed() : la contrainte unique en base couvre aussi les agences
        // soft-deleted. On aligne donc le helper sur cette réalité, sinon il
        // dirait « disponible » pour un préfixe que la validation rejettera.
        return ! Agency::withTrashed()->where('ref_prefix', strtoupper($prefix))->exists();
    }

    /**
     * Valide le token de vérification d'email.
     *
     * Idempotent : on conserve le token et on no-op si l'email est déjà vérifié.
     * Ainsi un second clic sur le lien (double-clic, préchargement par un
     * antivirus/scanner d'email, onglet rouvert) renvoie toujours un succès,
     * au lieu d'un faux « lien expiré ».
     */
    public function verifyEmail(string $token): ?User
    {
        $user = User::where('email_verification_token', $token)->first();

        if (! $user) {
            return null;
        }

        // Un lien oublié dans une boîte mail ne confirme plus rien au bout d'une semaine
        if (! $user->email_verified_at && ! $user->email_verification_envoye_le?->gt(now()->subDays(7))) {
            return null;
        }

        if (! $user->email_verified_at) {
            $user->update(['email_verified_at' => now()]);
        }

        return $user;
    }

    // ─── Helpers privés ─────────────────────────────────────────────────────

    /**
     * Génère un slug unique à partir du nom (atlantique-voyages, atlantique-voyages-2, ...).
     */
    private function generateUniqueSlug(string $name): string
    {
        $baseSlug = Str::slug($name);
        if (empty($baseSlug)) {
            $baseSlug = 'agence-' . Str::random(6);
        }

        $slug = $baseSlug;
        $i    = 2;
        // withTrashed() : éviter de réutiliser le slug d'une agence soft-deleted
        // (collision possible avec la contrainte unique en base → 500).
        while (Agency::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $baseSlug . '-' . $i++;
            if ($i > 100) {
                // sécurité — ne devrait jamais arriver
                $slug = $baseSlug . '-' . Str::random(4);
                break;
            }
        }

        return $slug;
    }

    /**
     * Génère un préfixe unique (3 lettres) basé sur les initiales du nom.
     *
     * "Atlantique Voyages"      → AVO  (1ère lettre de chaque mot, padding sur la dernière)
     * "Sahara"                  → SAH  (3 premières lettres)
     * Si conflict → on ajoute un chiffre
     */
    private function generateUniquePrefix(string $name): string
    {
        // Les mots du nom, sans accents ni signes : « Élite Voyages » → ELITE, VOYAGES ;
        // « Diop & Fils » → DIOP, FILS ; « 221 Travel » → TRAVEL
        preg_match_all('/[A-Z][A-Z0-9]*/', strtoupper(Str::ascii($name)), $trouves);
        $words = $trouves[0];

        $candidate = '';
        if (count($words) >= 3) {
            // 3 mots ou + : prendre la 1ère lettre des 3 premiers mots
            $candidate = substr($words[0], 0, 1) . substr($words[1], 0, 1) . substr($words[2], 0, 1);
        } elseif (count($words) === 2) {
            // 2 mots : 1ère lettre du 1er + 2 premières du 2ème
            $candidate = substr($words[0], 0, 1) . substr($words[1], 0, 2);
        } elseif (count($words) === 1) {
            // 1 seul mot : 3 premières lettres
            $candidate = substr($words[0], 0, 3);
        } else {
            $candidate = 'AGN';
        }

        $candidate = preg_replace('/[^A-Z]/', '', $candidate);
        $candidate = str_pad($candidate, 3, 'X');
        $candidate = substr($candidate, 0, 3);

        // Si pris, essayer des variantes : AVO → AV1, AV2, ..., puis BVO, CVO...
        $original = $candidate;
        $i = 1;
        // withTrashed() : un préfixe « libre » selon le scope par défaut peut
        // appartenir à une agence soft-deleted → la contrainte unique en base
        // lèverait une 500 au moment du Agency::create(). On compte donc aussi
        // les agences supprimées pour générer un préfixe réellement disponible.
        while (Agency::withTrashed()->where('ref_prefix', $candidate)->exists()) {
            if ($i <= 9) {
                $candidate = substr($original, 0, 2) . $i;
            } else {
                // En dernier recours : random
                $candidate = strtoupper(Str::random(3));
                // Forcer en lettres uniquement
                $candidate = preg_replace('/[^A-Z]/', 'X', $candidate);
            }
            $i++;
            if ($i > 100) break;
        }

        return $candidate;
    }

    /**
     * Crée des données de démo dans l'agence nouvellement créée.
     * Le tenant context doit être défini AVANT cet appel.
     */
    private function seedDemoData(Agency $agency): void
    {
        // 3 clients de démo
        $client1 = Client::create([
            'nom'    => 'Diop',
            'prenom' => 'Aïssatou',
            'email'  => 'aissatou.demo+' . $agency->id . '@example.test',
            'telephone' => '+221 77 000 00 01',
        ]);

        Client::create([
            'nom'    => 'Sarr',
            'prenom' => 'Modou',
            'email'  => 'modou.demo+' . $agency->id . '@example.test',
            'telephone' => '+221 77 000 00 02',
        ]);

        Client::create([
            'nom'    => 'Ndiaye',
            'prenom' => 'Fatima',
            'email'  => 'fatima.demo+' . $agency->id . '@example.test',
            'telephone' => '+221 77 000 00 03',
        ]);

        // Un hôtel proposé dans les réservations, et une excursion avec sa première date
        try {
            Produit::create(['nom' => '[DÉMO] Hôtel Le Méridien Casablanca', 'type' => 'hotel', 'prix_base' => 70000, 'actif' => true]);

            $voyage = Voyage::create([
                'categorie' => 'Excursion', 'nom' => '[DÉMO] Excursion île de Gorée', 'duree' => '1 jour', 'destination' => 'Gorée',
                'inclus' => "Traversée aller-retour\nVisite guidée\nDéjeuner", 'actif' => true,
            ]);
            $voyage->tarifs()->createMany([
                ['libelle' => 'Adulte', 'prix' => 15000, 'personnes' => 1, 'position' => 0, 'actif' => true],
                ['libelle' => 'Enfant', 'prix' => 8000, 'personnes' => 1, 'position' => 1, 'actif' => true],
            ]);
            $voyage->departs()->create(['date_depart' => now()->addDays(30)->toDateString(), 'places' => 20]);
        } catch (\Throwable $e) {
            // Les données de démo ne doivent jamais empêcher une inscription
            report($e);
        }
    }
}
