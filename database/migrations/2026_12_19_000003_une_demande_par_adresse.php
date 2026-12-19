<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Une seule demande de démo et une seule demande d'accès par adresse e-mail. Les demandes déjà
 * en double sont réunies dans la plus récente (son lien est le dernier reçu).
 */
return new class extends Migration
{
    private const A_GARDER = ['prenom', 'telephone', 'societe', 'message', 'admin_notes'];

    public function up(): void
    {
        DB::transaction(function () {
            $doubles = DB::table('access_requests')->select('type', 'email')->groupBy('type', 'email')->havingRaw('COUNT(*) > 1')->get();
            foreach ($doubles as $d) {
                $lignes = DB::table('access_requests')->where('type', $d->type)->where('email', $d->email)->orderByDesc('id')->get();
                $gardee = $lignes->shift();
                $complement = [];
                foreach (self::A_GARDER as $champ) {
                    if (blank($gardee->{$champ}) && ($valeur = $lignes->pluck($champ)->first(fn ($v) => filled($v)))) {
                        $complement[$champ] = $valeur;
                    }
                }
                if ($complement) {
                    DB::table('access_requests')->where('id', $gardee->id)->update($complement);
                }
                DB::table('access_requests')->whereIn('id', $lignes->pluck('id'))->delete();
            }
        });

        Schema::table('access_requests', fn (Blueprint $t) => $t->unique(['type', 'email'], 'access_requests_type_email_unique'));
    }

    public function down(): void
    {
        Schema::table('access_requests', fn (Blueprint $t) => $t->dropUnique('access_requests_type_email_unique'));
    }
};
