<?php

namespace Tests\Feature;

use App\Services\Sauvegarde;
use App\Support\AlerteErreur;
use App\Support\Coffre;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/** Copies de la base et des pièces : complètes, illisibles sans la clé, envoyées ailleurs et relues. */
class SauvegardeTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dossier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sauvegarde-' . Str::random(10);
        File::makeDirectory($this->dossier . '/app', 0755, true);
        File::makeDirectory($this->dossier . '/logs', 0755, true);
        $this->app->useStoragePath($this->dossier);
        config(['database.sauvegarde.disque' => null, 'services.platform.alert_email' => null]);
        if (! env('MYSQLDUMP_PATH') && is_file('C:/xampp/mysql/bin/mysqldump.exe')) {
            config(['database.sauvegarde.mysqldump' => 'C:/xampp/mysql/bin/mysqldump.exe']);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dossier);
        parent::tearDown();
    }

    private function poser(string $chemin, string $contenu): void
    {
        File::ensureDirectoryExists(dirname($this->dossier . '/app/' . $chemin));
        File::put($this->dossier . '/app/' . $chemin, $contenu);
    }

    /** @return array<int, string> */
    private function copies(string $modele = '*'): array
    {
        return array_map('basename', glob($this->dossier . '/app/sauvegardes/' . $modele) ?: []);
    }

    private function ailleurs(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        config(['database.sauvegarde.disque' => 'sauvegarde']);

        return Storage::fake('sauvegarde');
    }

    /** Hébergeur S3 simulé : chaque réponse est une fonction qui reçoit la commande. */
    private function s3(callable ...$reponses): void
    {
        $file = new MockHandler();
        foreach ($reponses as $r) {
            $file->append($r);
        }
        config(['database.sauvegarde.disque' => 'sauvegarde', 'filesystems.disks.sauvegarde' => [
            'handler' => $file, 'key' => 'id', 'secret' => 'cle', 'bucket' => 'copies', 'endpoint' => 'https://s3.test.invalid', 'retries' => 0,
        ] + config('filesystems.disks.sauvegarde')]);
        Storage::forgetDisk('sauvegarde');
    }

    #[Test]
    public function the_night_copy_holds_the_base_and_the_client_files_out_of_reach(): void
    {
        $distant = $this->ailleurs();
        $this->poser('visas/agency_1/passeport.pdf', 'PASSEPORT-EN-TEXTE');
        $this->poser('public/agency-logos/logo.png', 'LOGO');
        $this->poser('imports/vieux.xlsx', 'IMPORT');
        $this->poser('.gitignore', '*');

        $this->assertSame(0, Artisan::call('sauvegarde:base'), Artisan::output());

        $this->assertCount(1, $this->copies('*.sql.gz.chiffre'));
        $this->assertCount(1, $this->copies('pieces-*.zip.chiffre'));
        $this->assertCount(2, $this->copies(), 'Aucune version lisible ne reste à côté');
        foreach ($this->copies() as $nom) {
            $contenu = $distant->get('sauvegardes/' . $nom);
            $this->assertSame(File::get($this->dossier . '/app/sauvegardes/' . $nom), $contenu);
            $this->assertStringStartsWith(Coffre::MARQUE, $contenu);
            $this->assertStringNotContainsString('PASSEPORT-EN-TEXTE', $contenu);
        }

        // La semaine suivante, la relecture rapporte tout et l'ouvre
        $code = Artisan::call('sauvegarde:verifier');
        $sortie = Artisan::output();
        $this->assertSame(0, $code, $sortie);
        $this->assertMatchesRegularExpression('/\(\d{2,} tables\)/', $sortie);
        $this->assertStringContainsString('(2 fichiers)', $sortie);
        $this->assertCount(2, $this->copies(), 'La relecture ne laisse rien derrière elle');
    }

    #[Test]
    public function unchanged_files_are_not_copied_again_before_a_week(): void
    {
        $this->poser('suivi/a.jpg', 'A');
        $premiere = Sauvegarde::pieces();
        $this->assertNotNull($premiere);
        $this->travel(1)->days();
        $this->assertNull(Sauvegarde::pieces());

        $this->poser('suivi/b.jpg', 'B');
        $this->assertNotNull(Sauvegarde::pieces());
        $this->assertCount(2, $this->copies('pieces-*'));

        // La copie extérieure expire : sans rien de neuf, on en refait une chaque semaine
        foreach (glob($this->dossier . '/app/sauvegardes/pieces-*') as $f) {
            touch($f, now()->subDays(8)->getTimestamp());
        }
        $this->travel(1)->days();
        $this->assertNotNull(Sauvegarde::pieces());
    }

    #[Test]
    public function a_missed_night_is_caught_up_and_only_encrypted_copies_leave(): void
    {
        $distant = $this->ailleurs();
        $this->poser('sauvegardes/base-2026-01-01-020000.sql.gz.chiffre', Coffre::MARQUE . 'un');
        $this->poser('sauvegardes/base-2026-01-02-020000.sql.gz.chiffre', Coffre::MARQUE . 'deux');
        $this->poser('sauvegardes/base-2026-01-03-020000.sql.gz', 'EN CLAIR');
        $distant->put('sauvegardes/base-2026-01-01-020000.sql.gz.chiffre', Coffre::MARQUE . 'un');

        $this->assertSame(['base-2026-01-02-020000.sql.gz.chiffre'], Sauvegarde::envoyer());
        $this->assertSame([], Sauvegarde::envoyer());
        $this->assertCount(2, $distant->files('sauvegardes'));
    }

    #[Test]
    public function old_copies_go_but_never_the_last_one(): void
    {
        foreach (['base-1.sql.gz.chiffre' => 40, 'base-2.sql.gz.chiffre' => 30, 'pieces-1-aa.zip.chiffre' => 50, 'reste.part' => 1, 'pieces-2-bb.zip' => 1] as $nom => $jours) {
            $this->poser('sauvegardes/' . $nom, 'x');
            touch($this->dossier . '/app/sauvegardes/' . $nom, now()->subDays($jours)->getTimestamp());
        }
        Sauvegarde::ranger(14);
        $this->assertSame(['base-2.sql.gz.chiffre', 'pieces-1-aa.zip.chiffre'], $this->copies());
    }

    #[Test]
    public function a_damaged_or_late_copy_is_reported(): void
    {
        $distant = $this->ailleurs();
        $this->assertSame(1, Artisan::call('sauvegarde:verifier'));
        $this->assertStringContainsString('Aucune copie de la base', Artisan::output());

        $this->assertSame(0, Artisan::call('sauvegarde:base'), Artisan::output());
        $nom = $this->copies('*.sql.gz.chiffre')[0];
        $bon = $distant->get('sauvegardes/' . $nom);
        $distant->put('sauvegardes/' . $nom, substr($bon, 0, -40));
        $this->assertSame(1, Artisan::call('sauvegarde:verifier'));
        $this->assertStringContainsString('ne se relit pas', Artisan::output());

        $distant->put('sauvegardes/' . $nom, $bon);
        $this->travel(3)->days();
        $this->assertSame(1, Artisan::call('sauvegarde:verifier'));
        $this->assertStringContainsString("n'ont pas été faites", Artisan::output());
    }

    #[Test]
    public function with_the_server_gone_a_copy_comes_back_from_outside(): void
    {
        $distant = $this->ailleurs();
        $this->poser('voyages/1/affiche.jpg', 'AFFICHE');
        Sauvegarde::pieces();
        Sauvegarde::envoyer();
        $nom = $this->copies()[0];
        File::cleanDirectory($this->dossier . '/app');

        Artisan::call('sauvegarde:ouvrir');
        $this->assertStringContainsString($nom, Artisan::output());
        $vers = $this->dossier . '/rendu.zip';
        $this->assertSame(0, Artisan::call('sauvegarde:ouvrir', ['fichier' => $nom, '--vers' => $vers]), Artisan::output());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($vers));
        $this->assertSame('AFFICHE', $zip->getFromName('voyages/1/affiche.jpg'));
        $zip->close();
        $this->assertTrue($distant->exists('sauvegardes/' . $nom));
    }

    #[Test]
    public function each_upload_is_signed_with_its_md5_and_refusals_are_explained(): void
    {
        $this->poser('sauvegardes/base-2026-01-01-020000.sql.gz.chiffre', 'contenu');
        $recu = null;
        $this->s3(fn () => new Result(['Contents' => []]), function (CommandInterface $c) use (&$recu) {
            $recu = $c->toArray();

            return new Result([]);
        });
        Sauvegarde::envoyer();
        $this->assertSame('sauvegardes/base-2026-01-01-020000.sql.gz.chiffre', $recu['Key']);
        $this->assertSame(base64_encode(md5('contenu', true)), $recu['ContentMD5']);
        $this->assertArrayNotHasKey('ACL', $recu);

        foreach (['InvalidAccessKeyId' => 'clé refusée', 'NoSuchBucket' => 'espace introuvable', 'AccessDenied' => "n'a pas le droit"] as $code => $attendu) {
            $this->s3(fn (CommandInterface $c) => new AwsException('brut', $c, ['code' => $code, 'response' => new \GuzzleHttp\Psr7\Response(403)]));
            try {
                Sauvegarde::envoyer();
                $this->fail('Un refus doit se voir');
            } catch (\App\Exceptions\SauvegardeImpossible $e) {
                $this->assertStringContainsString($attendu, $e->getMessage());
            }
        }
    }

    #[Test]
    public function the_lock_is_tested_by_trying_to_erase(): void
    {
        $depot = fn () => new Result(['VersionId' => 'v1']);
        $this->s3($depot, fn (CommandInterface $c) => new AwsException('verrou', $c, ['code' => 'AccessDenied', 'response' => new \GuzzleHttp\Psr7\Response(403)]));
        $this->assertTrue(Sauvegarde::verrouActif());
        $this->s3($depot, fn () => new Result([]));
        $this->assertFalse(Sauvegarde::verrouActif());
        $this->s3(fn () => new Result([]));
        $this->assertFalse(Sauvegarde::verrouActif());
    }

    /** Un envoi différé ordinaire est abandonné quand la requête ou la commande échoue : c'était le cas de l'alerte. */
    #[Test]
    public function the_alert_still_leaves_when_the_command_fails(): void
    {
        config(['services.platform.alert_email' => 'alerte@test.local']);
        $this->withDefer();
        $this->app->forgetInstance(DeferredCallbackCollection::class);
        $this->app['env'] = 'production';
        $e = new \App\Exceptions\SauvegardeImpossible('essai');
        try {
            AlerteErreur::signaler($e);
            $this->assertTrue($this->app->make(DeferredCallbackCollection::class)->first()->always);
        } finally {
            $this->app['env'] = 'testing';
            $this->app->forgetInstance(DeferredCallbackCollection::class);
            Cache::forget('alerte-erreur:' . sha1(get_class($e) . $e->getFile() . $e->getLine()));
        }
    }
}
