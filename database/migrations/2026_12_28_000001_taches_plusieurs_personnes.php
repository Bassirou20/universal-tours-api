<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Une tâche peut être confiée à plusieurs membres : chacun la voit et reçoit ses rappels.
 * Sans aucune ligne ici, elle est à toute l'équipe. `taches.assigne_a` reste la première
 * personne (voir App\Models\Tache).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tache_membres', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tache_id')->constrained('taches')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->unique(['tache_id', 'user_id']);
        });

        DB::statement('insert into tache_membres (tache_id, user_id) select id, assigne_a from taches where assigne_a is not null');
    }

    public function down(): void
    {
        Schema::dropIfExists('tache_membres');
    }
};
