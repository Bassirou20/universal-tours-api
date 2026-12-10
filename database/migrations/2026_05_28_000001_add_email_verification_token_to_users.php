<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajoute un token de vérification d'email pour l'auto-inscription.
 *
 * Le token est généré lors de l'inscription et envoyé dans l'email de bienvenue.
 * L'utilisateur clique sur le lien → on valide et on set email_verified_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email_verification_token', 64)->nullable()->after('email_verified_at');
            $table->index('email_verification_token', 'users_email_verif_token_idx');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_email_verif_token_idx');
            $table->dropColumn('email_verification_token');
        });
    }
};
