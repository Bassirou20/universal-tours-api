<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rappels de fin d'abonnement déjà envoyés (J-5, J-1, jour J, retard) : un seul par
 * échéance, même si la tâche du matin tourne deux fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rappels_abonnement', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_id')->constrained('agencies')->cascadeOnDelete();
            // « j5:2027-01-22 », « essai-j0:2027-01-22 », « retard:2027-01-22 »
            $t->string('cle', 40);
            $t->timestamp('created_at')->nullable();
            $t->unique(['agency_id', 'cle']);
        });

        // Ce que l'ancien rappel (3 jours avant, puis retard) a déjà envoyé ne repart pas
        $maintenant = now();
        $deja = [];
        foreach (DB::table('agencies')->whereNull('deleted_at')->get(['id', 'status', 'next_billing_at', 'trial_ends_at']) as $a) {
            $fin = $a->next_billing_at ? Carbon::parse($a->next_billing_at) : null;
            $essai = $a->trial_ends_at ? Carbon::parse($a->trial_ends_at) : null;
            if ($a->status === 'active' && $fin && $fin->between($maintenant, $maintenant->copy()->addDays(3))) {
                $deja[] = ['agency_id' => $a->id, 'cle' => 'j5:' . $fin->toDateString(), 'created_at' => $maintenant];
            }
            if ($a->status === 'past_due' && $fin) {
                $deja[] = ['agency_id' => $a->id, 'cle' => 'retard:' . $fin->toDateString(), 'created_at' => $maintenant];
            }
            if ($a->status === 'trial' && $essai && $essai->isPast()) {
                $deja[] = ['agency_id' => $a->id, 'cle' => 'essai-j0:' . $essai->toDateString(), 'created_at' => $maintenant];
            } elseif ($a->status === 'trial' && $essai && $essai->lte($maintenant->copy()->addDays(3))) {
                $deja[] = ['agency_id' => $a->id, 'cle' => 'essai-j5:' . $essai->toDateString(), 'created_at' => $maintenant];
            }
        }
        foreach (array_chunk($deja, 500) as $lot) {
            DB::table('rappels_abonnement')->insertOrIgnore($lot);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rappels_abonnement');
    }
};
