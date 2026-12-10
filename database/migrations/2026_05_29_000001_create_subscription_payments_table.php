<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Table `subscription_payments` — paiements d'abonnement des agences au SaaS.
 *
 * Ce n'est PAS un paiement client→agence (ceux-ci sont dans `paiements`).
 * Ici il s'agit du flux agence→Universal Tours (la souscription/renouvellement
 * de l'abonnement plateforme).
 *
 * Un paiement passe par les états : pending → paid | failed | canceled.
 * Le provider 'manual' correspond à une extension faite à la main par le
 * super-admin (virement, mobile money hors-ligne, geste commercial...).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agency_id')
                ->constrained('agencies')
                ->cascadeOnDelete();

            $table->string('plan', 30)
                ->comment('starter | standard | pro | enterprise');

            // Montant en plus petite unité de la devise (XOF n'a pas de décimales)
            $table->unsignedBigInteger('amount')
                ->comment('Montant payé dans la devise (XOF : entier)');
            $table->char('currency', 3)->default('XOF');

            $table->unsignedTinyInteger('cycle_months')->default(1)
                ->comment('Nombre de mois couverts par ce paiement');

            $table->string('provider', 30)
                ->comment('manual | paydunya | cinetpay | ...');

            // Référence interne unique (token de checkout) renvoyée au provider
            $table->string('reference', 64)->unique();

            // Référence/token côté provider (invoice token PayDunya, etc.)
            $table->string('provider_ref', 191)->nullable()->index();

            $table->string('status', 20)->default('pending')
                ->comment('pending | paid | failed | canceled');

            $table->timestamp('paid_at')->nullable();

            // Snapshot brut de la réponse provider (webhook payload, etc.)
            $table->json('meta')->nullable();

            // User à l'origine (owner qui a lancé le checkout, ou super-admin)
            $table->foreignId('initiated_by')->nullable()
                ->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['agency_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
