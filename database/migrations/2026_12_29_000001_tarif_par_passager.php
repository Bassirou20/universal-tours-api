<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un billet pour plusieurs passagers : chacun son prix d'achat et ses frais (2026-12-29).
 * Vides, la vente garde un seul prix pour tous : rien ne change pour les billets déjà enregistrés.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->decimal('prix_achat', 12, 2)->nullable()->after('pnr');
            $table->decimal('frais', 12, 2)->nullable()->after('prix_achat');
        });
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->dropColumn(['prix_achat', 'frais']);
        });
    }
};
