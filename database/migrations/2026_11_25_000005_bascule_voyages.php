<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bascule vers Voyages : voyage sur mesure issu d'une cotation, et lien vers l'ancien
 * événement ou forfait repris (la reprise peut être relancée sans rien doubler).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voyages', function (Blueprint $t) {
            $t->boolean('sur_mesure')->default(false)->after('actif');
            $t->unsignedBigInteger('legacy_produit_id')->nullable()->after('sur_mesure')->index();
        });
        Schema::table('voyage_tarifs', function (Blueprint $t) {
            $t->unsignedBigInteger('legacy_forfait_id')->nullable()->after('actif');
        });
        Schema::table('cotations', function (Blueprint $t) {
            $t->foreignId('inscription_id')->nullable()->after('reservation_id')->constrained('inscriptions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cotations', fn (Blueprint $t) => $t->dropConstrainedForeignId('inscription_id'));
        Schema::table('voyage_tarifs', fn (Blueprint $t) => $t->dropColumn('legacy_forfait_id'));
        Schema::table('voyages', function (Blueprint $t) {
            $t->dropIndex(['legacy_produit_id']);
            $t->dropColumn(['sur_mesure', 'legacy_produit_id']);
        });
    }
};
