<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 4-BIS multi-tenancy — Ajout de `agency_id` sur les tables "cascade".
 *
 * Ces tables ne sont pas directement attachées à une agence en théorie
 * (elles sont liées via une autre table qui a déjà agency_id), MAIS certains
 * controllers les requêtent en direct (`Paiement::with(...)`, `Avoir::query()`)
 * → sans agency_id direct, le Global Scope ne s'applique pas → FUITE.
 *
 * Tables concernées (8) :
 *   1. paiements                 (via factures.agency_id)
 *   2. client_avoirs             (via clients.agency_id)
 *   3. participants              (via reservations.agency_id)
 *   4. lignes_reservation        (via reservations.agency_id)
 *   5. reservation_assurances    (via reservations.agency_id)
 *   6. reservation_evisa_details (via reservations.agency_id)
 *   7. reservation_flight_details(via reservations.agency_id)
 *   8. reservation_penalites     (via reservations.agency_id)
 *
 * Stratégie :
 *  a. ADD agency_id NULL
 *  b. Backfill via JOIN sur la table parent
 *  c. MODIFY NOT NULL + INDEX + FK
 */
return new class extends Migration
{
    /**
     * Map table → table parent → colonne FK
     * (la table parent doit déjà avoir agency_id).
     */
    private const TABLES = [
        'paiements'                  => ['parent' => 'factures',     'fk' => 'facture_id'],
        'client_avoirs'              => ['parent' => 'clients',      'fk' => 'client_id'],
        'participants'               => ['parent' => 'reservations', 'fk' => 'reservation_id'],
        'lignes_reservation'         => ['parent' => 'reservations', 'fk' => 'reservation_id'],
        'reservation_assurances'     => ['parent' => 'reservations', 'fk' => 'reservation_id'],
        'reservation_evisa_details'  => ['parent' => 'reservations', 'fk' => 'reservation_id'],
        'reservation_flight_details' => ['parent' => 'reservations', 'fk' => 'reservation_id'],
        'reservation_penalites'      => ['parent' => 'reservations', 'fk' => 'reservation_id'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $config) {
            $this->addAgencyIdViaJoin($table, $config['parent'], $config['fk']);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES, true) as $table => $_) {
            $this->removeAgencyIdFromTable($table);
        }
    }

    /**
     * Ajoute agency_id à une table en backfillant via la table parent.
     */
    private function addAgencyIdViaJoin(string $table, string $parentTable, string $fkColumn): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        if (Schema::hasColumn($table, 'agency_id')) {
            return; // idempotent
        }

        $fkName  = "fk_{$table}_agency";
        $idxName = "idx_{$table}_agency";

        // ─── a. ADD COLUMN nullable ──────────────────────────────────────────
        Schema::table($table, function (Blueprint $t) use ($idxName) {
            $t->unsignedBigInteger('agency_id')->nullable()->after('id');
            $t->index('agency_id', $idxName);
        });

        // ─── b. Backfill via JOIN sur la table parent ────────────────────────
        // UPDATE table t JOIN parent p ON t.fk = p.id SET t.agency_id = p.agency_id
        DB::statement("
            UPDATE `{$table}` t
            INNER JOIN `{$parentTable}` p ON t.`{$fkColumn}` = p.id
            SET t.agency_id = p.agency_id
            WHERE t.agency_id IS NULL
        ");

        // ─── b-bis. Lignes orphelines : assigner à agence par défaut (id=1) ──
        // (cas où une ligne aurait perdu son parent, pour ne pas bloquer le NOT NULL)
        DB::table($table)->whereNull('agency_id')->update(['agency_id' => 1]);

        // ─── c. MODIFY NOT NULL ──────────────────────────────────────────────
        DB::statement("ALTER TABLE `{$table}` MODIFY `agency_id` BIGINT UNSIGNED NOT NULL");

        // ─── d. FK vers agencies(id) ─────────────────────────────────────────
        Schema::table($table, function (Blueprint $t) use ($fkName) {
            $t->foreign('agency_id', $fkName)
                ->references('id')
                ->on('agencies')
                ->onDelete('restrict')
                ->onUpdate('cascade');
        });
    }

    private function removeAgencyIdFromTable(string $table): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'agency_id')) {
            return;
        }

        $fkName  = "fk_{$table}_agency";
        $idxName = "idx_{$table}_agency";

        Schema::table($table, function (Blueprint $t) use ($fkName, $idxName) {
            try { $t->dropForeign($fkName); } catch (\Throwable $e) {}
            try { $t->dropIndex($idxName); } catch (\Throwable $e) {}
            $t->dropColumn('agency_id');
        });
    }
};
