<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index pour la vitesse quand les tables grossissent.
 *
 * Toutes les listes sont filtrées par agence puis triées (ou bornées) par date :
 * un index (agence, date) permet à la base de lire directement les 20 lignes affichées
 * au lieu de parcourir puis trier toutes les lignes de l'agence. Même chose pour les
 * totaux du mois du tableau de bord (encaissements, réservations du mois).
 *
 * Aucune donnée n'est modifiée. Sans effet si l'index existe déjà.
 */
return new class extends Migration
{
    /** table => [nom de l'index, colonnes] */
    private const INDEX = [
        'reservations'  => ['idx_reservations_agence_creation', ['agency_id', 'created_at']],
        'factures'      => ['idx_factures_agence_creation',     ['agency_id', 'created_at']],
        'paiements'     => ['idx_paiements_agence_date',        ['agency_id', 'date_paiement']],
        'clients'       => ['idx_clients_agence_creation',      ['agency_id', 'created_at']],
        'activity_logs' => ['idx_activity_logs_agence_date',    ['agency_id', 'created_at']],
        'depenses'      => ['idx_depenses_agence_date',         ['agency_id', 'date_depense']],
        'client_avoirs' => ['idx_client_avoirs_agence_creation', ['agency_id', 'created_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEX as $table => [$nom, $colonnes]) {
            if (! Schema::hasTable($table) || Schema::hasIndex($table, $nom)) {
                continue;
            }
            Schema::table($table, fn (Blueprint $t) => $t->index($colonnes, $nom));
        }
    }

    public function down(): void
    {
        foreach (self::INDEX as $table => [$nom]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $nom)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($nom));
            }
        }
    }
};
