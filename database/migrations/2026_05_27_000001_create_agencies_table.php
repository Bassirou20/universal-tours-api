<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 1 multi-tenancy — Création de la table `agencies`.
 *
 * Chaque ligne représente une agence cliente du SaaS Universal Tours.
 * Toutes les données métier (clients, réservations, factures, etc.) seront
 * rattachées à une agence via la colonne `agency_id` ajoutée dans les
 * migrations suivantes.
 *
 * Note : la FK `owner_id` vers `users(id)` n'est PAS définie ici car le
 * champ `users.agency_id` n'existe pas encore. On la posera dans la
 * migration Step 2 une fois `users.agency_id` créé pour éviter un cycle
 * de dépendance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agencies', function (Blueprint $table) {
            $table->id();

            // ── Identité publique ──────────────────────────────────────────
            $table->string('name', 255)
                ->comment('Nom commercial de l\'agence (affiché sur factures, app)');

            $table->string('slug', 60)
                ->unique()
                ->comment('Identifiant URL-friendly, ex: "universal-tours"');

            $table->string('ref_prefix', 3)
                ->unique()
                ->comment('Préfixe 3 lettres pour les références (ex: UTA, SHV)');

            // ── Contact / Branding (visibles sur factures, etc.) ───────────
            $table->string('email_contact', 255)->nullable();
            $table->string('phone', 50)->nullable();
            $table->text('address')->nullable();
            $table->string('logo_url', 500)->nullable();
            $table->text('invoice_footer')->nullable()
                ->comment('Pied de page personnalisé sur factures PDF');

            // ── Settings ───────────────────────────────────────────────────
            $table->string('timezone', 50)->default('Africa/Dakar');
            $table->char('currency', 3)->default('XOF');
            $table->char('language', 2)->default('fr');

            // ── Plan & Statut ──────────────────────────────────────────────
            $table->string('plan', 30)->default('trial')
                ->comment('trial | starter | standard | pro | enterprise');

            $table->string('status', 20)->default('trial')
                ->comment('trial | active | past_due | suspended | canceled');

            $table->timestamp('trial_ends_at')->nullable()
                ->comment('Fin de la période d\'essai gratuite');

            $table->timestamp('subscribed_at')->nullable()
                ->comment('Date du premier paiement (passage trial → active)');

            $table->timestamp('next_billing_at')->nullable()
                ->comment('Prochaine échéance de facturation');

            // ── Propriétaire (FK posée dans Step 2) ────────────────────────
            $table->unsignedBigInteger('owner_id')->nullable()
                ->comment('User propriétaire de l\'agence (rôle owner)');

            // ── Timestamps + Soft Delete ───────────────────────────────────
            $table->timestamps();
            $table->softDeletes();

            // ── Index pour requêtes admin (super-admin dashboard) ──────────
            $table->index('status');
            $table->index('plan');
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agencies');
    }
};
