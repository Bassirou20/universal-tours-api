<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Travail du comptable (2026-12-30) : les mois clôturés de chaque agence, et la date à laquelle
 * le prix d'achat d'une vente a été confirmé (une vente à prix coûtant n'est plus à compléter).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clotures_mois', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->char('mois', 7); // AAAA-MM
            // 1 tant que le mois est clôturé, vide une fois rouvert : une seule clôture en cours par mois
            $table->boolean('actif')->nullable()->default(true);
            $table->json('chiffres')->nullable();
            $table->foreignId('cloture_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cloture_le')->nullable();
            $table->foreignId('rouvert_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rouvert_le')->nullable();
            $table->string('motif_reouverture', 500)->nullable();
            $table->timestamps();
            $table->unique(['agency_id', 'mois', 'actif']);
        });
        foreach (['reservations', 'demandes_visa'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->timestamp('achat_confirme_le')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['reservations', 'demandes_visa'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn('achat_confirme_le'));
        }
        Schema::dropIfExists('clotures_mois');
    }
};
