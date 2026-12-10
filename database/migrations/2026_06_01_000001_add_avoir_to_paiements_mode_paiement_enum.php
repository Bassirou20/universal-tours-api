<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ajoute le mode « avoir » à l'ENUM paiements.mode_paiement.
 *
 * Un règlement par avoir (imputation sur le portefeuille prépayé du client)
 * crée désormais un VRAI paiement de mode « avoir » dans la caisse — il faut
 * donc que la colonne ENUM accepte cette valeur, sinon MySQL strict la tronque.
 * Voir App\Services\AvoirService et Paiement::MODE_AVOIR.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE paiements
            MODIFY mode_paiement
            ENUM('especes','carte','virement','wave','orange_money','free_money','cheque','avoir')
            NOT NULL
        ");
    }

    public function down(): void
    {
        // Repli vers les anciens modes : on bascule les paiements « avoir »
        // existants en 'especes' pour ne pas violer la contrainte ENUM réduite.
        DB::statement("UPDATE paiements SET mode_paiement = 'especes' WHERE mode_paiement = 'avoir'");

        DB::statement("
            ALTER TABLE paiements
            MODIFY mode_paiement
            ENUM('especes','carte','virement','wave','orange_money','free_money','cheque')
            NOT NULL
        ");
    }
};
