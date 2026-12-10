<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Crée la base des tests à côté de la base de travail : même structure, aucune donnée
 * réelle, seulement deux agences de démonstration. Les tests n'écrivent plus jamais
 * dans la base de travail.
 */
class PreparerBaseDeTest extends Command
{
    protected $signature = 'tests:preparer-base {--base=universal_tours_test : Nom de la base des tests} {--si-absente : Ne rien faire si elle existe déjà}';
    protected $description = 'Crée (ou recrée) la base utilisée par les tests, sans aucune donnée réelle';

    public function handle(): int
    {
        $source = (string) config('database.connections.mysql.database');
        $cible = (string) $this->option('base');
        if (! str_contains($cible, 'test') || $cible === $source || ! preg_match('/^[a-z0-9_]+$/', $cible)) {
            $this->error("Le nom de la base des tests doit contenir « test » et être différent de « {$source} ».");

            return self::FAILURE;
        }
        if ($this->option('si-absente') && DB::selectOne('select 1 as ok from information_schema.schemata where schema_name = ?', [$cible])) {
            $this->line("La base {$cible} existe déjà.");

            return self::SUCCESS;
        }

        $s = DB::selectOne('select default_character_set_name as c, default_collation_name as o from information_schema.schemata where schema_name = ?', [$source]);
        DB::statement("drop database if exists `{$cible}`");
        DB::statement("create database `{$cible}` character set {$s->c} collate {$s->o}");

        // Structure seulement, à partir de la base de travail (les anciennes migrations ne
        // sont pas rejouées : la structure est exactement celle qui tourne)
        DB::statement("set foreign_key_checks = 0");
        try {
            foreach (DB::select("show full tables from `{$source}` where Table_type = 'BASE TABLE'") as $t) {
                $table = array_values((array) $t)[0];
                $sql = DB::selectOne("show create table `{$source}`.`{$table}`")->{'Create Table'};
                DB::statement(preg_replace('/ AUTO_INCREMENT=\d+/', '', str_replace("CREATE TABLE `{$table}`", "CREATE TABLE `{$cible}`.`{$table}`", $sql)));
            }
            DB::statement("insert into `{$cible}`.`migrations` select * from `{$source}`.`migrations`");
        } finally {
            DB::statement("set foreign_key_checks = 1");
        }

        // Deux agences de démonstration (isolation entre agences)
        config(['database.connections.mysql.database' => $cible]);
        DB::purge('mysql');
        Artisan::call('db:seed', ['--class' => \Database\Seeders\AgencySeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => \Database\Seeders\SaharaVoyagesSeeder::class, '--force' => true]);
        \App\Support\Tenant::set(1, false);
        \App\Models\User::create(['agency_id' => 1, 'nom' => 'Test', 'prenom' => 'Agence', 'email' => 'agence1@test.local', 'password' => bcrypt(\Illuminate\Support\Str::random(32)), 'role' => 'owner', 'actif' => true]);
        $client = \App\Models\Client::create(['agency_id' => 1, 'nom' => 'Client', 'prenom' => 'Démo']);
        $r = \App\Models\Reservation::create(['agency_id' => 1, 'client_id' => $client->id, 'type' => 'hotel', 'statut' => 'confirmee', 'reference' => 'DEMO-TEST-1', 'montant_total' => 10000]);
        \App\Services\EncaissementService::encaisser(\App\Services\FacturationService::garantir($r), ['montant' => 5000, 'mode_paiement' => 'especes'], null);
        \App\Support\Tenant::reset();
        // Un compte plateforme : il reçoit les alertes (nouvel abonné, etc.)
        \App\Models\User::create(['agency_id' => null, 'nom' => 'Plateforme', 'prenom' => 'Test', 'email' => 'plateforme@test.local', 'password' => bcrypt(\Illuminate\Support\Str::random(32)), 'role' => 'super_admin', 'actif' => true]);

        $this->info("Base {$cible} prête : " . count(DB::select('show tables')) . ' tables, 2 agences de démonstration.');

        return self::SUCCESS;
    }
}
