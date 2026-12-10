<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 4 multi-tenancy — Ajout de `agency_id` sur les 9 tables métier.
 *
 * Tables concernées (DOIVENT avoir agency_id pour isolation directe) :
 *   1. clients
 *   2. produits
 *   3. forfaits
 *   4. fournisseurs
 *   5. reservations
 *   6. factures
 *   7. depenses
 *   8. activity_logs
 *   9. notifications
 *
 * Stratégie 2-step (zéro downtime, safe) pour chaque table :
 *   a. ALTER TABLE ADD COLUMN agency_id BIGINT NULL + INDEX
 *   b. UPDATE table SET agency_id = 1 (backfill vers Universal Tours)
 *   c. ALTER TABLE MODIFY agency_id BIGINT NOT NULL
 *   d. ADD FOREIGN KEY agency_id REFERENCES agencies(id)
 *
 * Idempotent : ré-exécutable sans planter (vérifie Schema::hasColumn).
 */
return new class extends Migration
{
    /**
     * Liste des tables à migrer (en respectant les dépendances éventuelles).
     */
    private const TABLES = [
        'clients',
        'produits',
        'forfaits',
        'fournisseurs',
        'reservations',
        'factures',
        'depenses',
        'activity_logs',
        'notifications',
    ];

    public function up(): void
    {
        // Garde-fou : l'agence par défaut doit exister
        $agencyExists = DB::table('agencies')->where('id', 1)->exists();
        if (! $agencyExists) {
            throw new \RuntimeException(
                'Migration impossible : agence id=1 introuvable. ' .
                'Lance : php artisan db:seed --class=AgencySeeder'
            );
        }

        foreach (self::TABLES as $table) {
            $this->addAgencyIdToTable($table);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $this->removeAgencyIdFromTable($table);
        }
    }

    /**
     * Ajoute agency_id à une table en suivant la stratégie 2-step.
     */
    private function addAgencyIdToTable(string $table): void
    {
        if (! Schema::hasTable($table)) {
            // Table absente — on saute (cas où une table aurait été renommée/supprimée)
            return;
        }

        if (Schema::hasColumn($table, 'agency_id')) {
            // Colonne déjà présente — on saute pour idempotence
            return;
        }

        $fkName = "fk_{$table}_agency";
        $idxName = "idx_{$table}_agency";

        // ─── Étape a : ajouter la colonne en NULL ─────────────────────────────
        Schema::table($table, function (Blueprint $t) use ($table, $idxName) {
            $t->unsignedBigInteger('agency_id')->nullable()->after('id');
            $t->index('agency_id', $idxName);
        });

        // ─── Étape b : backfill → toutes les lignes existantes vers agence 1 ──
        DB::table($table)
            ->whereNull('agency_id')
            ->update(['agency_id' => 1]);

        // ─── Étape c : passer en NOT NULL ──────────────────────────────────────
        // (raw SQL pour éviter la dépendance à doctrine/dbal sur ce point précis)
        DB::statement("ALTER TABLE `{$table}` MODIFY `agency_id` BIGINT UNSIGNED NOT NULL");

        // ─── Étape d : poser la FK vers agencies(id) ──────────────────────────
        Schema::table($table, function (Blueprint $t) use ($fkName) {
            $t->foreign('agency_id', $fkName)
                ->references('id')
                ->on('agencies')
                ->onDelete('restrict')   // empêche de supprimer une agence ayant des données
                ->onUpdate('cascade');
        });
    }

    /**
     * Retire agency_id d'une table (rollback).
     */
    private function removeAgencyIdFromTable(string $table): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'agency_id')) {
            return;
        }

        $fkName  = "fk_{$table}_agency";
        $idxName = "idx_{$table}_agency";

        Schema::table($table, function (Blueprint $t) use ($fkName, $idxName) {
            // Drop FK puis index puis colonne (ordre important sur MySQL)
            try { $t->dropForeign($fkName); } catch (\Throwable $e) {}
            try { $t->dropIndex($idxName); } catch (\Throwable $e) {}
            $t->dropColumn('agency_id');
        });
    }
};
