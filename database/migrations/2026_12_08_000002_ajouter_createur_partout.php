<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Qui a créé chaque enregistrement : une colonne `created_by` sur les tables
 * qui n'en avaient pas, puis le passé repris du journal d'activité quand il
 * connaît l'auteur. Les autres lignes restent sans auteur : rien n'est inventé.
 */
return new class extends Migration
{
    /** Tables qui reçoivent la colonne. */
    private const NOUVELLES = ['clients', 'reservations', 'factures', 'demandes_visa', 'cotations', 'depenses', 'fournisseurs', 'produits', 'voyages'];

    /** Table => [colonne de l'auteur, nom du modèle dans le journal]. */
    private const REPRISE = [
        'clients'       => ['created_by', 'Client'],
        'reservations'  => ['created_by', 'Reservation'],
        'factures'      => ['created_by', 'Facture'],
        'demandes_visa' => ['created_by', 'DemandeVisa'],
        'cotations'     => ['created_by', 'Cotation'],
        'depenses'      => ['created_by', 'Depense'],
        'fournisseurs'  => ['created_by', 'Fournisseur'],
        'produits'      => ['created_by', 'Produit'],
        'voyages'       => ['created_by', 'Voyage'],
        'inscriptions'  => ['created_by', 'Inscription'],
        'dossiers'      => ['created_by', 'Dossier'],
        'paiements'     => ['user_id', 'Paiement'],
        'client_avoirs' => ['user_id', 'ClientAvoir'],
    ];

    public function up(): void
    {
        foreach (self::NOUVELLES as $table) {
            if (! Schema::hasColumn($table, 'created_by')) {
                Schema::table($table, fn (Blueprint $t) => $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete());
            }
        }

        // Reprise : la première création notée au journal, dans la même agence,
        // par un membre qui existe encore. Seules les lignes sans auteur changent.
        foreach (self::REPRISE as $table => [$colonne, $modele]) {
            DB::statement("
                UPDATE {$table} t
                JOIN (
                    SELECT l.model_id, l.agency_id, l.user_id
                    FROM activity_logs l
                    JOIN (
                        SELECT model_id, MIN(id) AS premier
                        FROM activity_logs
                        WHERE action = 'created' AND model_type = ? AND user_id IS NOT NULL
                        GROUP BY model_id
                    ) p ON p.premier = l.id
                    JOIN users u ON u.id = l.user_id
                ) a ON a.model_id = t.id AND a.agency_id = t.agency_id
                SET t.{$colonne} = a.user_id
                WHERE t.{$colonne} IS NULL
            ", [$modele]);
        }
    }

    public function down(): void
    {
        foreach (self::NOUVELLES as $table) {
            if (Schema::hasColumn($table, 'created_by')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropForeign(['created_by']);
                    $t->dropColumn('created_by');
                });
            }
        }
    }
};
