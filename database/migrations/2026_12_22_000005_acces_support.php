<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le super-admin n'entre dans une agence qu'avec l'accord de son propriétaire, pour un
 * temps donné : une ligne par demande (voir App\Models\AccesSupport).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acces_support', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies')->cascadeOnDelete();
            $t->foreignId('demande_par')->nullable()->constrained('users')->nullOnDelete();
            $t->string('motif', 500);
            $t->unsignedSmallInteger('duree_heures');
            $t->string('statut', 20)->default('en_attente');
            $t->foreignId('decide_par')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decide_le')->nullable();
            $t->string('reponse', 500)->nullable();
            $t->timestamp('expire_le')->nullable();
            $t->timestamp('termine_le')->nullable();
            $t->timestamps();
            $t->index(['agency_id', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acces_support');
    }
};
