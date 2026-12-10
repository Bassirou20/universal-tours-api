<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dernier numéro de facture par préfixe : deux factures créées en même temps se suivent. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facture_compteurs', function (Blueprint $t) {
            $t->string('prefixe', 60)->primary();
            $t->unsignedInteger('dernier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('facture_compteurs');
    }
};
