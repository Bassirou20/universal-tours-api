<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Mentions légales et coordonnées de paiement PROPRES À CHAQUE AGENCE.
 *
 * Avant : la facture et le devis PDF affichaient en dur les coordonnées
 * d'Universal Tours (NINEA, RIB, numéro Wave, adresse, logo), y compris sur
 * les documents des autres agences dès qu'un champ était vide.
 *
 * Cette migration :
 *  1. ajoute les champs à la table agencies (tous facultatifs) ;
 *  2. reprend les valeurs historiques d'Universal Tours dans SES propres
 *     champs, uniquement là où ils sont vides, pour que ses documents restent
 *     identiques. Les autres agences ne sont pas touchées.
 */
return new class extends Migration
{
    private const UNIVERSAL_TOURS = [
        'address'           => 'Villa n°D40, Cité BCEAO – Nord Foire – Dakar, Sénégal',
        'legal_mentions'    => 'NINEA : 010321503 | RC : SN.DKR.2023 B.22726',
        'paiement_mobile'   => '+221 77 579 96 01',
        'paiement_virement' => 'SN04801007119035000143 (Banque Agricole)',
        'paiement_especes'  => 'Au bureau (Cité BCEAO, Nord Foire)',
        'paiement_whatsapp' => '+221 77 579 96 01 (suivi paiement)',
    ];

    public function up(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->string('legal_mentions', 255)->nullable()->after('invoice_footer');
            $table->string('paiement_mobile', 150)->nullable()->after('legal_mentions');
            $table->string('paiement_virement', 255)->nullable()->after('paiement_mobile');
            $table->string('paiement_especes', 255)->nullable()->after('paiement_virement');
            $table->string('paiement_whatsapp', 150)->nullable()->after('paiement_especes');
        });

        $ut = DB::table('agencies')->whereRaw('LOWER(name) = ?', ['universal tours'])->first();
        if (! $ut) {
            return;
        }

        $updates = [];
        foreach (self::UNIVERSAL_TOURS as $col => $value) {
            if (blank($ut->{$col} ?? null)) {
                $updates[$col] = $value;
            }
        }

        // Logo : l'ancien logo par défaut des PDF devient le logo de l'agence
        if (blank($ut->logo_url) && file_exists(public_path('assets/logounivtours.png'))) {
            $path = "agency-logos/agency-{$ut->id}-universal-tours.png";
            Storage::disk('public')->put($path, file_get_contents(public_path('assets/logounivtours.png')));
            $updates['logo_url'] = Storage::disk('public')->url($path);
        }

        if ($updates) {
            DB::table('agencies')->where('id', $ut->id)->update($updates);
        }
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table) {
            $table->dropColumn(['legal_mentions', 'paiement_mobile', 'paiement_virement', 'paiement_especes', 'paiement_whatsapp']);
        });
    }
};
