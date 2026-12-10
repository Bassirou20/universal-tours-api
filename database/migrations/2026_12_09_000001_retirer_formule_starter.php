<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trois formules depuis le 2026-12-09 : Standard, Pro, Entreprise.
 * Les agences encore en Starter passent en Standard (même échéance ;
 * elles paieront le prix Standard au prochain renouvellement).
 *
 * L'historique des paiements (subscription_payments.plan = 'starter') est
 * gardé tel quel : c'est ce qui a été payé.
 *
 * Les agences concernées sont notées dans leur journal d'activité, ce qui
 * permet aussi de les retrouver pour revenir en arrière à la main.
 */
return new class extends Migration
{
    public function up(): void
    {
        $agences = DB::table('agencies')->where('plan', 'starter')->get(['id']);
        if ($agences->isEmpty()) {
            return;
        }

        $now = now();
        DB::table('agencies')->whereIn('id', $agences->pluck('id'))->update(['plan' => 'standard', 'updated_at' => $now]);

        DB::table('activity_logs')->insert($agences->map(fn ($a) => [
            'agency_id'   => $a->id,
            'user_id'     => null,
            'action'      => 'abonnement',
            'model_type'  => null,
            'model_id'    => null,
            'description' => 'Formule Starter retirée par la plateforme : passage en Standard (même échéance)',
            'changes'     => json_encode(['formule' => ['avant' => 'Starter', 'apres' => 'Standard']], JSON_UNESCAPED_UNICODE),
            'ip_address'  => null,
            'created_at'  => $now,
            'updated_at'  => $now,
        ])->all());
    }

    public function down(): void
    {
        $ids = DB::table('activity_logs')
            ->where('action', 'abonnement')
            ->where('description', 'Formule Starter retirée par la plateforme : passage en Standard (même échéance)')
            ->pluck('agency_id');

        DB::table('agencies')->whereIn('id', $ids)->where('plan', 'standard')->update(['plan' => 'starter', 'updated_at' => now()]);
    }
};
