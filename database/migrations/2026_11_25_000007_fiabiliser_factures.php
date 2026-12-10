<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Nature d'une facture (dossier ou pénalité), trace des annulations, paiement annulable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factures', function (Blueprint $t) {
            $t->string('nature', 20)->default('dossier')->after('statut');
            $t->string('motif_annulation', 500)->nullable()->after('nature');
            $t->timestamp('annulee_le')->nullable()->after('motif_annulation');
            $t->unsignedBigInteger('annulee_par')->nullable()->after('annulee_le');
        });
        DB::table('factures')->where('numero', 'like', 'PEN-%')->update(['nature' => 'penalite']);
        DB::statement("ALTER TABLE paiements MODIFY statut ENUM('recu','en_attente','echoue','annule') NOT NULL DEFAULT 'recu'");
        Schema::table('paiements', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->nullable()->after('facture_id');
            $t->string('motif_annulation', 500)->nullable()->after('notes');
            $t->timestamp('annule_le')->nullable()->after('motif_annulation');
            $t->unsignedBigInteger('annule_par')->nullable()->after('annule_le');
        });
    }

    public function down(): void
    {
        Schema::table('paiements', fn (Blueprint $t) => $t->dropColumn(['user_id', 'motif_annulation', 'annule_le', 'annule_par']));
        DB::table('paiements')->where('statut', 'annule')->update(['statut' => 'echoue']);
        DB::statement("ALTER TABLE paiements MODIFY statut ENUM('recu','en_attente','echoue') NOT NULL DEFAULT 'recu'");
        Schema::table('factures', fn (Blueprint $t) => $t->dropColumn(['nature', 'motif_annulation', 'annulee_le', 'annulee_par']));
    }
};
