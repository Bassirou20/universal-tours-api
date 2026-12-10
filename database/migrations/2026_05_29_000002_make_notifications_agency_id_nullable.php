<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rend notifications.agency_id nullable.
 *
 * Les notifications « plateforme » (destinées au super_admin, qui n'appartient
 * à aucune agence) n'ont pas d'agency_id. Le reste des notifications agence
 * continue de porter un agency_id non nul via le trait BelongsToAgency.
 *
 * Nécessite doctrine/dbal pour le change() (déjà présent dans ce projet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('agency_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('agency_id')->nullable(false)->change();
        });
    }
};
