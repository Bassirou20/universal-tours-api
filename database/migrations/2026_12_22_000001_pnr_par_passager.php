<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un billet pour plusieurs passagers : chacun son PNR (2026-12-22).
 * Les billets déjà enregistrés avaient un seul PNR pour tous : chaque passager le reçoit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->string('pnr', 50)->nullable()->after('role');
        });

        DB::statement("UPDATE participants p
            JOIN reservation_flight_details f ON f.reservation_id = p.reservation_id
            SET p.pnr = UPPER(LEFT(TRIM(f.pnr), 50))
            WHERE p.role = 'passenger' AND p.pnr IS NULL AND f.pnr IS NOT NULL AND TRIM(f.pnr) <> ''");
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->dropColumn('pnr');
        });
    }
};
