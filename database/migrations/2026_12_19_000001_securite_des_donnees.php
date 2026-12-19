<?php

use App\Services\ChiffrerDonnees;
use App\Support\Coffre;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sécurité : numéros de passeport chiffrés (avec une empreinte pour les retrouver),
 * double vérification à la connexion, appareils connus, lien de confirmation qui expire.
 */
return new class extends Migration
{
    private const LONGUEURS = ['clients' => 40, 'demandes_visa_demandeurs' => 40, 'inscription_voyageurs' => 40, 'participants' => 255];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->text('double_secret')->nullable();
            $t->text('double_codes')->nullable();
            $t->timestamp('double_active_le')->nullable();
            $t->unsignedBigInteger('double_dernier_pas')->nullable();
            $t->json('appareils')->nullable();
            $t->timestamp('email_verification_envoye_le')->nullable();
        });
        // Les liens de confirmation déjà envoyés restent valables quelques jours
        DB::table('users')->whereNotNull('email_verification_token')->whereNull('email_verified_at')->update(['email_verification_envoye_le' => now()]);

        foreach (ChiffrerDonnees::COLONNES as $table => $colonne) {
            Schema::table($table, function (Blueprint $t) use ($colonne) {
                $t->text($colonne)->nullable()->change();
                $t->char('passeport_index', 40)->nullable()->after($colonne)->index();
            });
        }
        ChiffrerDonnees::enBase();
    }

    public function down(): void
    {
        foreach (ChiffrerDonnees::COLONNES as $table => $colonne) {
            DB::table($table)->whereNotNull($colonne)->orderBy('id')->select('id', $colonne)->chunkById(500, function ($lignes) use ($table, $colonne) {
                foreach ($lignes as $l) {
                    $clair = Coffre::ouvrir($l->{$colonne});
                    if ($clair === null) {
                        throw new RuntimeException("Numéro illisible dans {$table} #{$l->id} : APP_KEY a changé, on ne l'efface pas.");
                    }
                    DB::table($table)->where('id', $l->id)->update([$colonne => $clair]);
                }
            });
            Schema::table($table, function (Blueprint $t) use ($table, $colonne) {
                $t->dropIndex(['passeport_index']);
                $t->dropColumn('passeport_index');
                $t->string($colonne, self::LONGUEURS[$table])->nullable()->change();
            });
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['double_secret', 'double_codes', 'double_active_le', 'double_dernier_pas', 'appareils', 'email_verification_envoye_le']));
    }
};
