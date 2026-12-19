<?php

namespace App\Services;

use App\Support\Coffre;
use App\Support\FichiersPrives;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Chiffre ce qui était encore en clair. Se relance sans risque : ce qui l'est déjà n'est pas touché. */
class ChiffrerDonnees
{
    public const COLONNES = [
        'clients' => 'passeport_numero',
        'demandes_visa_demandeurs' => 'passeport_numero',
        'inscription_voyageurs' => 'passeport_numero',
        'participants' => 'passeport',
    ];

    /** Numéros de passeport, et leurs traces dans le journal d'activité. */
    public static function enBase(): int
    {
        $faits = 0;
        foreach (self::COLONNES as $table => $colonne) {
            DB::table($table)->whereNotNull($colonne)->select('id', $colonne)->chunkById(500, function ($lignes) use ($table, $colonne, &$faits) {
                foreach ($lignes as $l) {
                    if (Coffre::estFermee($l->{$colonne})) {
                        continue;
                    }
                    DB::table($table)->where('id', $l->id)->update([
                        $colonne => Coffre::fermer($l->{$colonne}),
                        'passeport_index' => Coffre::empreinte($l->{$colonne}) ?: null,
                    ]);
                    $faits++;
                }
            });
        }
        DB::table('activity_logs')->where('changes', 'like', '%passeport%')->select('id', 'changes')->chunkById(500, function ($lignes) {
            foreach ($lignes as $l) {
                $c = json_decode((string) $l->changes, true);
                $neuf = is_array($c) ? self::masquerJournal($c) : null;
                if ($neuf !== null && $neuf !== $c) {
                    DB::table('activity_logs')->where('id', $l->id)->update(['changes' => json_encode($neuf)]);
                }
            }
        });

        return $faits;
    }

    /** Le journal dit qu'un numéro a changé, sans le recopier en entier. */
    public static function masquerJournal(array $changements): array
    {
        unset($changements['passeport_index']);
        foreach (['passeport_numero', 'passeport'] as $k) {
            foreach (['avant', 'apres'] as $cote) {
                $v = $changements[$k][$cote] ?? null;
                if (is_string($v) && ! str_starts_with($v, '•')) {
                    $changements[$k][$cote] = Coffre::masquer(Coffre::ouvrir($v));
                }
            }
        }

        return $changements;
    }

    /** Passeports, photos et justificatifs déjà reçus. */
    public static function fichiers(): int
    {
        $faits = 0;
        $chiffrer = function (?string $disque, ?string $chemin) use (&$faits) {
            if ($chemin && Storage::disk($disque ?: 'local')->exists($chemin) && FichiersPrives::chiffrer($disque ?: 'local', $chemin)) {
                $faits++;
            }
        };
        foreach (['evisa_documents', 'documents_suivi'] as $table) {
            DB::table($table)->select('id', 'disk', 'path')->chunkById(200, fn ($l) => $l->each(fn ($d) => $chiffrer($d->disk, $d->path)));
        }
        DB::table('demandes_visa_demandeurs')->whereNotNull('photo_path')->select('id', 'photo_path')->chunkById(200, fn ($l) => $l->each(fn ($d) => $chiffrer('local', $d->photo_path)));

        return $faits;
    }

    /** Anciennes sauvegardes encore en clair sur le serveur. */
    public static function sauvegardes(): int
    {
        $faits = 0;
        foreach (glob(storage_path('app/sauvegardes/*.sql.gz')) ?: [] as $f) {
            $quand = filemtime($f);
            self::fermerSauvegarde($f);
            touch($f . '.chiffre', $quand); // garde sa date : elle sera effacée à son tour
            $faits++;
        }

        return $faits;
    }

    /** Remplace « x.sql.gz » par « x.sql.gz.chiffre » et rend le nouveau chemin. */
    public static function fermerSauvegarde(string $fichier): string
    {
        $chiffre = $fichier . '.chiffre';
        $entree = fopen($fichier, 'rb');
        $sortie = fopen($chiffre . '.part', 'wb');
        try {
            Coffre::chiffrerFlux($entree, $sortie);
        } finally {
            fclose($entree);
            fclose($sortie);
        }
        @chmod($chiffre . '.part', 0600);
        rename($chiffre . '.part', $chiffre);
        unlink($fichier);

        return $chiffre;
    }
}
