<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use Illuminate\Support\Facades\DB;

/**
 * Fusionne deux fiches du même client : tous les dossiers de la seconde passent sur la
 * première, qui ne reprend que ce qui lui manque. La seconde va dans la corbeille.
 */
class ClientFusion
{
    /** Les dossiers d'un client (ses tâches suivent aussi, sans compter comme un dossier). */
    public const TABLES = ['reservations', 'demandes_visa', 'inscriptions', 'cotations', 'client_avoirs', 'evisa_documents', 'dossiers'];

    public static function fusionner(Client $garde, Client $absorbe): array
    {
        return DB::transaction(function () use ($garde, $absorbe) {
            // Toujours dans le même ordre : deux fusions croisées ne se bloquent pas
            $verrous = Client::whereKey([$garde->id, $absorbe->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($verrous->count() === 2, 422, "Une de ces fiches n'existe plus.");
            [$g, $a] = [$verrous[$garde->id], $verrous[$absorbe->id]];

            $deplaces = 0;
            foreach (self::TABLES as $table) {
                $deplaces += DB::table($table)->where('agency_id', $g->agency_id)->where('client_id', $a->id)->update(['client_id' => $g->id]);
            }
            DB::table('taches')->where('agency_id', $g->agency_id)->where('client_id', $a->id)->update(['client_id' => $g->id]);
            $neuf = [];
            foreach (['prenom', 'email', 'telephone', 'adresse', 'pays', 'date_naissance', 'passeport_numero', 'passeport_expiration'] as $k) {
                if (blank($g->{$k}) && filled($a->{$k})) {
                    $neuf[$k] = $a->{$k};
                }
            }
            if (filled($a->notes) && ! str_contains((string) $g->notes, trim($a->notes))) {
                $neuf['notes'] = trim($g->notes . "\n" . $a->notes);
            }
            $a->delete();
            if ($neuf) {
                $g->update($neuf);
            }
            AvoirService::recomputeChain((int) $g->id);
            ActivityLog::record('updated', "Fiches client fusionnées : #{$a->id} ({$a->prenom} {$a->nom}) vers #{$g->id}", $g, ['fusion' => ['avant' => $a->id, 'apres' => $g->id]]);

            return ['dossiers' => $deplaces, 'client' => $g->fresh()];
        });
    }
}
