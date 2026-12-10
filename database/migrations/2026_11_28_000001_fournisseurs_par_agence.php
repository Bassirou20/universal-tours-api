<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un fournisseur appartient à son agence : deux agences peuvent travailler avec le même
 * (Air Sénégal…) et l'email devient facultatif. L'unicité de l'email ne vaut plus que
 * dans l'agence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fournisseurs', function (Blueprint $t) {
            $t->dropUnique('fournisseurs_email_unique');
        });
        Schema::table('fournisseurs', function (Blueprint $t) {
            $t->string('email')->nullable()->change();
            $t->unique(['agency_id', 'email'], 'fournisseurs_agence_email_unique');
        });
    }

    public function down(): void
    {
        Schema::table('fournisseurs', function (Blueprint $t) {
            $t->dropUnique('fournisseurs_agence_email_unique');
            $t->string('email')->nullable(false)->change();
            $t->unique('email', 'fournisseurs_email_unique');
        });
    }
};
