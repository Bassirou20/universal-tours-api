<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cachet et signature de l'agence, posés sur ses factures, devis, reçus,
 * avoirs et cotations PDF.
 *
 * Le fichier est rangé hors du dossier public (disque « local ») : seuls les
 * administrateurs de l'agence le voient, et les PDF le lisent sur le disque.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('agencies', 'cachet_path')) {
            return;
        }
        Schema::table('agencies', function (Blueprint $table) {
            $table->string('cachet_path')->nullable()->after('logo_url');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('agencies', 'cachet_path')) {
            return;
        }
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn('cachet_path');
        });
    }
};
