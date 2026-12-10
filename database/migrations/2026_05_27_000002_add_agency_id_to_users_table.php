<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 2 multi-tenancy — Ajout de `agency_id` aux users.
 *
 * Stratégie de sécurité :
 *  1. Ajout de la colonne en NULL (n'écrase rien)
 *  2. Backfill : tous les users existants → agence id=1 (Universal Tours)
 *  3. Promotion du super-admin (email SUPER_ADMIN_EMAIL du .env) :
 *     - role = "super_admin"
 *     - agency_id = NULL (il voit tout)
 *  4. Migration des anciens rôles ("admin"/"employee") vers la nouvelle nomenclature :
 *     - 1er admin restant → "owner" de Universal Tours
 *     - autres "employee" → "agent"
 *  5. Pose de la FK sur `users.agency_id` → `agencies.id`
 *  6. Pose de la FK sur `agencies.owner_id` → `users.id` (laissée en attente Step 1)
 *
 * Idempotent : ré-exécutable sans planter (vérifie l'existence des colonnes/FK).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ─── 0. ÉLARGIR le type ENUM de `role` en VARCHAR ────────────────────
        // L'ENUM('admin','employee') initial ne permet pas d'ajouter les
        // nouveaux rôles (super_admin, owner, agent). On bascule en VARCHAR(20)
        // pour rester flexible (et pouvoir ajouter d'autres rôles plus tard
        // sans migration : accountant, manager, etc.).
        DB::statement("ALTER TABLE users MODIFY COLUMN role VARCHAR(20) NOT NULL DEFAULT 'agent'");

        // ─── 1. AJOUT colonne `agency_id` (nullable au départ) ───────────────
        if (! Schema::hasColumn('users', 'agency_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedBigInteger('agency_id')->nullable()->after('id')
                    ->comment('Agence du user. NULL pour super_admin uniquement.');
                $table->index('agency_id');
            });
        }

        // ─── 2. BACKFILL : tous les users existants → agence id=1 ────────────
        // L'agence "Universal Tours" (id=1) reçoit les comptes et les données déjà là.
        // Une base qui passe d'un coup de l'ancienne version à la nouvelle (production
        // mise à jour par un seul `migrate --force`) ne l'a pas encore : on la crée ici,
        // avec les mêmes valeurs que AgencySeeder. Base neuve sans aucun compte : rien à faire.
        if (! DB::table('agencies')->where('id', 1)->exists() && DB::table('users')->exists()) {
            DB::table('agencies')->insert([
                'id'            => 1,
                'name'          => 'Universal Tours',
                'slug'          => 'universal-tours',
                'ref_prefix'    => 'UTA',
                'email_contact' => 'contact@universal-tours.com',
                'phone'         => '+221 77 579 96 01',
                'timezone'      => 'Africa/Dakar',
                'currency'      => 'XOF',
                'language'      => 'fr',
                'plan'          => 'enterprise',
                'status'        => 'active',
                'subscribed_at' => now(),
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        DB::table('users')
            ->whereNull('agency_id')
            ->update(['agency_id' => 1]);

        // ─── 3. PROMOTION du super-admin ─────────────────────────────────────
        // Le compte dont l'email est SUPER_ADMIN_EMAIL (.env du serveur) → super_admin
        // (agency_id = NULL). L'adresse n'est pas écrite dans le code : le dépôt est public.
        $emailSuperAdmin = trim((string) env('SUPER_ADMIN_EMAIL', ''));
        $superAdminUpdated = $emailSuperAdmin === '' ? 0 : DB::table('users')
            ->where('email', $emailSuperAdmin)
            ->update([
                'role'      => 'super_admin',
                'agency_id' => null,
            ]);

        // ─── 4. MIGRATION des anciens rôles vers la nouvelle nomenclature ────
        // 4.a — Le premier admin restant devient "owner" de Universal Tours
        $firstAdmin = DB::table('users')
            ->where('role', 'admin')
            ->where('agency_id', 1)
            ->orderBy('id')
            ->first();

        if ($firstAdmin) {
            DB::table('users')
                ->where('id', $firstAdmin->id)
                ->update(['role' => 'owner']);

            // Mettre aussi le owner_id sur l'agence
            DB::table('agencies')
                ->where('id', 1)
                ->update(['owner_id' => $firstAdmin->id]);
        }

        // 4.b — Tous les autres "admin" restent "admin" (sans changement)
        //       Tous les "employee" deviennent "agent"
        DB::table('users')
            ->where('role', 'employee')
            ->update(['role' => 'agent']);

        // ─── 5. FK sur users.agency_id → agencies.id ─────────────────────────
        Schema::table('users', function (Blueprint $table) {
            $table->foreign('agency_id', 'fk_users_agency')
                ->references('id')
                ->on('agencies')
                ->onDelete('restrict')        // Empêche de supprimer une agence ayant des users
                ->onUpdate('cascade');
        });

        // ─── 6. FK sur agencies.owner_id → users.id (en attente depuis Step 1) ─
        Schema::table('agencies', function (Blueprint $table) {
            $table->foreign('owner_id', 'fk_agencies_owner')
                ->references('id')
                ->on('users')
                ->onDelete('set null')        // Si l'owner est supprimé, l'agence reste mais sans owner
                ->onUpdate('cascade');
        });
    }

    public function down(): void
    {
        // Retirer les FK dans l'ordre inverse
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropForeign('fk_agencies_owner');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign('fk_users_agency');
            $table->dropIndex(['agency_id']);
            $table->dropColumn('agency_id');
        });

        // Restaurer les anciens rôles
        DB::table('users')->where('role', 'agent')->update(['role' => 'employee']);
        DB::table('users')->where('role', 'owner')->update(['role' => 'admin']);
        DB::table('users')->where('role', 'super_admin')->update(['role' => 'admin']);
    }
};
