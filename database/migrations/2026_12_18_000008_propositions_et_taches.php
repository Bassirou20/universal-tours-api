<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proposition en ligne (lien secret, accord et questions du client), versions d'un même
 * devis, et tâches de l'équipe (écrites à la main ou créées automatiquement).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Versions d'un même devis : toutes portent l'id de la première
        Schema::table('cotations', fn (Blueprint $t) => $t->foreignId('origine_id')->nullable()->after('reference')->constrained('cotations')->nullOnDelete());

        Schema::create('cotation_liens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('cotation_id')->unique()->constrained('cotations')->cascadeOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->text('token_chiffre');
            $t->timestamp('premiere_ouverture')->nullable();
            $t->timestamp('derniere_ouverture')->nullable();
            $t->unsignedInteger('ouvertures')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Ce que le client répond sur la page : son accord, ou une question
        Schema::create('cotation_reponses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->foreignId('cotation_id')->constrained('cotations')->cascadeOnDelete();
            $t->string('type', 20); // accord | question
            $t->string('nom', 150);
            $t->text('message')->nullable();
            // Accord : ce qui a été accepté, figé (la cotation peut changer ensuite)
            $t->string('formule', 8)->nullable();
            $t->string('formule_nom', 80)->nullable();
            $t->decimal('montant', 15, 2)->nullable();
            $t->timestamps();
            $t->index(['cotation_id', 'type']);
        });

        Schema::create('taches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies');
            $t->string('titre', 190);
            $t->text('note')->nullable();
            $t->date('echeance')->nullable();
            $t->foreignId('assigne_a')->nullable()->constrained('users')->nullOnDelete(); // vide : toute l'équipe
            $t->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            // Ce que la tâche concerne : cotation, depart, inscription, reservation, visa, dossier
            $t->string('sujet_type', 20)->nullable();
            $t->unsignedBigInteger('sujet_id')->nullable();
            // Tâche créée automatiquement : sa sorte, et une clé pour ne jamais la créer deux fois
            $t->string('auto_type', 30)->nullable();
            $t->string('auto_cle', 80)->nullable();
            $t->timestamp('fait_le')->nullable();
            $t->foreignId('fait_par')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['agency_id', 'auto_cle']);
            $t->index(['agency_id', 'fait_le', 'echeance']);
            $t->index(['sujet_type', 'sujet_id']);
        });

        Schema::table('agencies', fn (Blueprint $t) => $t->json('tache_reglages')->nullable()->after('cotation_reglages'));
    }

    public function down(): void
    {
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn('tache_reglages'));
        Schema::dropIfExists('taches');
        Schema::dropIfExists('cotation_reponses');
        Schema::dropIfExists('cotation_liens');
        Schema::table('cotations', fn (Blueprint $t) => $t->dropConstrainedForeignId('origine_id'));
    }
};
