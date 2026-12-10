<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill : marque les utilisateurs EXISTANTS comme ayant l'email vérifié.
 *
 * Contexte : on active l'enforcement de la vérification d'email (middleware
 * EnsureEmailVerified) qui bloque les mutations tant que `email_verified_at`
 * est NULL. Sans ce backfill, tous les comptes créés AVANT cette fonctionnalité
 * (owners d'agences existantes, super_admin seedé, agents…) se retrouveraient
 * brutalement bloqués alors qu'ils utilisaient déjà l'application.
 *
 * On « grandfathered » donc les comptes existants : seuls les NOUVEAUX signups
 * (postérieurs à cette migration) devront vérifier leur email.
 *
 * Idempotent : ne touche que les lignes où email_verified_at IS NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        // Irréversible par nature : on ne peut pas distinguer les lignes
        // backfillées des vérifications réelles. No-op volontaire.
    }
};
