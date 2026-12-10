<?php

use App\Support\CotationReglages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cotations simplifiées :
 *  - agencies.cotation_reglages : chaque agence a sa façon de calculer
 *  - cotations : gain en %, par personne ou pour le groupe ; prix imposé
 *  - catégorie de ligne facultative ; les modèles redeviennent des cotations
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->json('cotation_reglages')->nullable();
        });

        Schema::table('cotations', function (Blueprint $table) {
            $table->string('gain_mode', 10)->default('pct')->after('gratuites');      // pct | personne | groupe
            $table->decimal('gain_montant', 14, 2)->default(0)->after('gain_mode');   // modes personne / groupe
            $table->decimal('prix_impose', 14, 2)->nullable()->after('gain_montant'); // prix / payant saisi à la main
        });
        DB::statement('ALTER TABLE cotation_lignes MODIFY categorie VARCHAR(60) NULL');

        // Plus de modèles : ceux qui existent restent disponibles comme cotations
        DB::table('cotations')->where('is_modele', true)->update(['is_modele' => false]);

        // Les agences qui chiffraient déjà gardent exactement leurs réglages
        $ids = DB::table('cotations')->distinct()->pluck('agency_id')
            ->merge(DB::table('agencies')->where('name', 'Universal Tours')->pluck('id'))->unique();
        DB::table('agencies')->whereIn('id', $ids)->update(['cotation_reglages' => json_encode(CotationReglages::HISTORIQUES)]);
    }

    public function down(): void
    {
        DB::table('cotation_lignes')->whereNull('categorie')->update(['categorie' => 'Autre']);
        DB::statement('ALTER TABLE cotation_lignes MODIFY categorie VARCHAR(60) NOT NULL');
        Schema::table('cotations', function (Blueprint $table) {
            $table->dropColumn(['gain_mode', 'gain_montant', 'prix_impose']);
        });
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn('cotation_reglages');
        });
    }
};
