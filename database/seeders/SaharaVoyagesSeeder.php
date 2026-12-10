<?php

namespace Database\Seeders;

use App\Models\Agency;
use App\Models\Client;
use App\Models\Facture;
use App\Models\Produit;
use App\Models\Reservation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Seeder de test — Crée une 2ème agence "Sahara Voyages" avec ses propres données.
 *
 * UTILISATION :
 *   php artisan db:seed --class=SaharaVoyagesSeeder
 *
 * Permet de tester l'isolation multi-tenancy en se connectant avec :
 *   Email    : aminata@sahara-voyages.test
 *   Password : password
 *
 * Le user authentifié verra UNIQUEMENT les données de Sahara Voyages :
 *   - 3 clients (Diop, Sow, Ba)
 *   - 2 produits (Hôtel, Billet)
 *   - 2 réservations
 *   - 2 factures
 *
 * AUCUNE donnée de Universal Tours ne doit être visible.
 *
 * Idempotent : ré-exécutable, supprime les anciennes données de Sahara avant de recréer.
 */
class SaharaVoyagesSeeder extends Seeder
{
    public function run(): void
    {
        // ─── 1. Trouver ou créer l'agence "Sahara Voyages" ───────────────────
        $agency = Agency::updateOrCreate(
            ['slug' => 'sahara-voyages'],
            [
                'name'          => 'Sahara Voyages',
                'ref_prefix'    => 'SHV',
                'email_contact' => 'contact@sahara-voyages.test',
                'phone'         => '+221 77 123 45 67',
                'address'       => 'Almadies, Dakar, Sénégal',
                'plan'          => Agency::PLAN_STANDARD,
                'status'        => Agency::STATUS_ACTIVE,
                'subscribed_at' => now(),
            ]
        );

        $this->command->info("Agence créée/mise à jour : {$agency->name} (id={$agency->id}, slug={$agency->slug})");

        // ─── 2. Nettoyage des anciennes données de Sahara (idempotence) ──────
        // On supprime les anciennes données pour repartir frais à chaque exécution.
        // Les FK CASCADE ne s'appliquent pas via Eloquent → on supprime manuellement.
        // On utilise withoutGlobalScopes pour bypasser le scope tenant (le seeder
        // peut tourner sans Tenant::set défini).
        $this->command->info("Nettoyage des anciennes données de Sahara Voyages...");

        // Récupérer les ids des entités à supprimer (sans scope)
        $clientIds = Client::withoutGlobalScopes()
            ->where('agency_id', $agency->id)
            ->pluck('id');
        $reservationIds = Reservation::withoutGlobalScopes()
            ->where('agency_id', $agency->id)
            ->pluck('id');

        // Suppression dans l'ordre (factures → réservations → clients → produits)
        Facture::withoutGlobalScopes()->where('agency_id', $agency->id)->forceDelete();
        Reservation::withoutGlobalScopes()->where('agency_id', $agency->id)->forceDelete();
        Client::withoutGlobalScopes()->where('agency_id', $agency->id)->forceDelete();
        Produit::withoutGlobalScopes()->where('agency_id', $agency->id)->forceDelete();

        // ─── 3. Définir le tenant courant pour les insertions auto ───────────
        // Avec Tenant::set(), le trait BelongsToAgency va injecter agency_id
        // automatiquement sur tous les Model::create() qui suivent.
        Tenant::set($agency->id, false);

        // ─── 4. Créer l'owner "Aminata Sarr" ─────────────────────────────────
        // User ne possède PAS le trait BelongsToAgency (sa relation agency est
        // déjà gérée manuellement), donc on passe agency_id explicitement.
        $owner = User::updateOrCreate(
            ['email' => 'aminata@sahara-voyages.test'],
            [
                'agency_id'           => $agency->id,
                'nom'                 => 'Sarr',
                'prenom'              => 'Aminata',
                'password'            => Hash::make('password'),
                'role'                => User::ROLE_OWNER,
                'actif'               => true,
                'must_change_password'=> false,
            ]
        );

        // Lier l'agence à son owner
        $agency->update(['owner_id' => $owner->id]);

        $this->command->info("Owner créé : {$owner->prenom} {$owner->nom} (id={$owner->id}, email={$owner->email})");

        // ─── 5. Créer un 2ème user "agent" pour tester les rôles ─────────────
        $agent = User::updateOrCreate(
            ['email' => 'moussa@sahara-voyages.test'],
            [
                'agency_id'           => $agency->id,
                'nom'                 => 'Ndiaye',
                'prenom'              => 'Moussa',
                'password'            => Hash::make('password'),
                'role'                => User::ROLE_AGENT,
                'actif'               => true,
                'must_change_password'=> false,
            ]
        );
        $this->command->info("Agent créé : {$agent->prenom} {$agent->nom} ({$agent->email})");

        // ─── 6. Créer 3 clients (auto-rattachés via trait BelongsToAgency) ───
        $clients = collect([
            ['nom' => 'Diop', 'prenom' => 'Fatou',   'email' => 'fatou.diop@example.com',   'telephone' => '+221770000001', 'pays' => 'Sénégal'],
            ['nom' => 'Sow',  'prenom' => 'Mamadou', 'email' => 'mamadou.sow@example.com',  'telephone' => '+221770000002', 'pays' => 'Sénégal'],
            ['nom' => 'Ba',   'prenom' => 'Khadija', 'email' => 'khadija.ba@example.com',   'telephone' => '+221770000003', 'pays' => 'Sénégal'],
        ])->map(fn ($data) => Client::create($data));

        $this->command->info("{$clients->count()} clients créés (auto-rattachés à Sahara via trait)");

        // ─── 7. Créer 2 produits ─────────────────────────────────────────────
        $produit1 = Produit::create([
            'type'        => 'hotel',
            'nom'         => 'Hôtel Le Méridien Dakar',
            'description' => 'Hôtel 5 étoiles avec vue mer',
            'prix_base'   => 150000,
            'devise'      => 'XOF',
            'actif'       => true,
        ]);

        $produit2 = Produit::create([
            'type'        => 'billet_avion',
            'nom'         => 'Dakar → Casablanca',
            'description' => 'Vol direct Royal Air Maroc',
            'prix_base'   => 320000,
            'devise'      => 'XOF',
            'actif'       => true,
        ]);

        $this->command->info("2 produits créés (Hôtel + Billet d'avion)");

        // ─── 8. Créer 2 réservations ─────────────────────────────────────────
        // La colonne `reference` est NOT NULL et générée normalement par
        // le hook booted() APRÈS l'insertion. On passe une référence explicite
        // ici pour bypasser ce souci (sera amélioré au Step 7 — numérotation par agence).
        $today = now()->format('Ymd');

        $reservation1 = Reservation::create([
            'reference'         => "SHV-HOT-{$today}-0001",
            'client_id'         => $clients[0]->id,
            'type'              => Reservation::TYPE_HOTEL,
            'produit_id'        => $produit1->id,
            'statut'            => Reservation::STATUT_CONFIRME,
            'nombre_personnes'  => 2,
            'montant_sous_total'=> 300000,
            'montant_taxes'     => 30000,
            'montant_total'     => 330000,
            'date_depart'       => now()->addDays(15)->toDateString(),
            'date_arrivee'      => now()->addDays(20)->toDateString(),
            'notes'             => '[SEED Sahara] Réservation hôtel pour Mme Diop',
        ]);

        $reservation2 = Reservation::create([
            'reference'         => "SHV-AV-{$today}-0001",
            'client_id'         => $clients[1]->id,
            'type'              => Reservation::TYPE_BILLET_AVION,
            'produit_id'        => $produit2->id,
            'statut'            => Reservation::STATUT_EN_ATTENTE,
            'nombre_personnes'  => 1,
            'montant_sous_total'=> 320000,
            'montant_taxes'     => 32000,
            'montant_total'     => 352000,
            'ville_depart'      => 'Dakar',
            'ville_arrivee'     => 'Casablanca',
            'compagnie'         => 'Royal Air Maroc',
            'date_depart'       => now()->addDays(7)->toDateString(),
            'date_arrivee'      => now()->addDays(7)->toDateString(),
            'notes'             => '[SEED Sahara] Vol pour M. Sow',
        ]);

        $this->command->info("2 réservations créées");

        // ─── 9. Créer 2 factures ─────────────────────────────────────────────
        Facture::create([
            'reservation_id'    => $reservation1->id,
            'numero'            => 'SHV-FAC-' . now()->format('Ymd') . '-0001',
            'date_facture'      => now()->toDateString(),
            'due_date'          => now()->addDays(30)->toDateString(),
            'montant_sous_total'=> 300000,
            'montant_taxes'     => 30000,
            'montant_total'     => 330000,
            'statut'            => 'impayee',
        ]);

        Facture::create([
            'reservation_id'    => $reservation2->id,
            'numero'            => 'SHV-FAC-' . now()->format('Ymd') . '-0002',
            'date_facture'      => now()->toDateString(),
            'due_date'          => now()->addDays(30)->toDateString(),
            'montant_sous_total'=> 320000,
            'montant_taxes'     => 32000,
            'montant_total'     => 352000,
            'statut'            => 'impayee',
        ]);

        $this->command->info("2 factures créées");

        // ─── 10. Reset du tenant pour ne pas polluer la suite ────────────────
        Tenant::reset();

        // ─── 11. Résumé final ────────────────────────────────────────────────
        $this->command->newLine();
        $this->command->info("════════════════════════════════════════════════════");
        $this->command->info("  SEEDER SAHARA VOYAGES TERMINÉ");
        $this->command->info("════════════════════════════════════════════════════");
        $this->command->info("  Agence  : {$agency->name} (id={$agency->id})");
        $this->command->info("  Owner   : {$owner->email}");
        $this->command->info("  Agent   : {$agent->email}");
        $this->command->info("  Pass    : password");
        $this->command->newLine();
        $this->command->info("  Données créées :");
        $this->command->info("    • {$clients->count()} clients");
        $this->command->info("    • 2 produits");
        $this->command->info("    • 2 réservations");
        $this->command->info("    • 2 factures");
        $this->command->newLine();
        $this->command->info("  Test isolation :");
        $this->command->info("    1. Login http://localhost:5173/login");
        $this->command->info("    2. aminata@sahara-voyages.test / password");
        $this->command->info("    3. Tu dois voir UNIQUEMENT ces données ci-dessus");
        $this->command->info("       (jamais celles de Universal Tours !)");
        $this->command->info("════════════════════════════════════════════════════");

        // (variables silencieusement utilisées pour éviter warnings)
        unset($clientIds, $reservationIds);
    }
}
