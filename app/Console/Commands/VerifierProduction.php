<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ChiffrerDonnees;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Passe en revue la configuration avant (et après) une mise en ligne. */
class VerifierProduction extends Command
{
    protected $signature = 'production:verifier';
    protected $description = 'Vérifie que le serveur est prêt pour la production';

    public function handle(): int
    {
        $erreurs = 0;
        $ligne = function (bool $ok, string $quoi, string $conseil = '') use (&$erreurs) {
            $ok || $erreurs++;
            $this->line(($ok ? '  <info>OK</info>     ' : '  <error>À FAIRE</error> ') . $quoi . ($ok || $conseil === '' ? '' : " : {$conseil}"));
        };

        $this->line('Application');
        $ligne(app()->isProduction(), 'APP_ENV=production', 'mettez APP_ENV=production');
        $ligne(! config('app.debug'), 'APP_DEBUG=false', 'sinon les erreurs affichent le code et les mots de passe');
        $ligne(filled(config('app.key')), 'APP_KEY', 'php artisan key:generate');
        $ligne(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL en https', 'le site Vercel ne peut pas appeler une API en http');
        $ligne(version_compare(PHP_VERSION, '8.3.0', '>='), 'PHP ' . PHP_VERSION, 'Laravel 13 demande PHP 8.3 ou plus');
        $origines = (array) config('cors.allowed_origins');
        $ligne($origines !== [] && ! in_array('*', $origines, true), 'CORS_ALLOWED_ORIGINS limité à votre site', 'mettez l\'adresse du site, par ex. https://app.hironda.com');

        $this->line('Base de données');
        try {
            DB::select('select 1');
            $ligne(true, 'connexion');
            $format = DB::selectOne("show variables like 'binlog_format'")?->Value;
            $bin = DB::selectOne("show variables like 'log_bin'")?->Value;
            $ligne($bin !== 'ON' || strtoupper((string) $format) !== 'STATEMENT', 'journal binaire compatible (ROW ou MIXED)', 'binlog_format=ROW, exigé par READ COMMITTED');
        } catch (\Throwable $e) {
            $ligne(false, 'connexion', $e->getMessage());
        }

        $this->line('Protection des données');
        $ligne(! in_array(strtolower((string) config('logging.channels.daily.level')), ['debug', 'info'], true), 'journaux techniques limités aux problèmes', 'LOG_LEVEL=warning');
        $lisibles = DIRECTORY_SEPARATOR === '/' ? array_filter(glob(base_path('.env*')) ?: [], fn ($f) => ! str_ends_with($f, '.example') && (fileperms($f) & 0007)) : [];
        $ligne($lisibles === [], 'fichiers de configuration fermés aux autres comptes du serveur', 'chmod 640 sur ' . implode(', ', array_map('basename', $lisibles)));
        $ligne((glob(storage_path('app/sauvegardes/*.sql.gz')) ?: []) === [], 'sauvegardes chiffrées', 'php artisan donnees:chiffrer');
        try {
            $clair = collect(ChiffrerDonnees::COLONNES)->sum(fn ($colonne, $table) => DB::table($table)->whereNotNull($colonne)->where($colonne, '!=', '')->where($colonne, 'not like', 'eyJ%')->count());
            $ligne($clair === 0, 'numéros de passeport chiffrés', "{$clair} encore en clair : php artisan donnees:chiffrer");
            $sans = User::where('role', User::ROLE_SUPER_ADMIN)->where('actif', true)->whereNull('double_active_le')->count();
            $ligne($sans === 0, 'double vérification des comptes super-admin', 'à activer depuis « Mon profil »');
        } catch (\Throwable $e) {
            $ligne(false, 'chiffrement de la base', 'php artisan migrate --force');
        }

        $this->line('Abonnements');
        $ligne(config('billing.provider') === 'paydunya', 'paiement réel (BILLING_PROVIDER=paydunya)', 'en « fake », les agences ne peuvent pas payer en ligne');
        $paydunya = (array) config('services.paydunya');
        $ligne(filled($paydunya['master_key'] ?? null) && filled($paydunya['private_key'] ?? null) && filled($paydunya['token'] ?? null), 'clés PayDunya', 'PAYDUNYA_MASTER_KEY, PAYDUNYA_PRIVATE_KEY, PAYDUNYA_TOKEN');
        $ligne(($paydunya['mode'] ?? 'test') === 'live', 'PayDunya en mode réel (PAYDUNYA_MODE=live)', 'en mode test, aucun argent n\'est encaissé');
        $ligne(str_starts_with((string) ($paydunya['callback_url'] ?? ''), 'https://'), 'adresse de confirmation PayDunya en https', 'PAYDUNYA_CALLBACK_URL=' . rtrim((string) config('app.url'), '/') . '/api/billing/webhook/paydunya');

        $this->line('Fonctionnement');
        $battement = Cache::get('planificateur:dernier');
        $ligne($battement && now()->diffInMinutes($battement, true) < 5, 'tâches automatiques (cron schedule:run)', 'ajoutez « * * * * * php artisan schedule:run » au cron du serveur');
        $ligne(filled(config('mail.mailers.smtp.host')) || config('mail.default') !== 'smtp', 'envoi d\'e-mails configuré', 'MAIL_HOST, MAIL_USERNAME, MAIL_PASSWORD');
        $ligne(filled(config('mail.from.address')), 'adresse d\'expédition', 'MAIL_FROM_ADDRESS');
        $ligne(filled(config('services.platform.alert_email')), 'e-mail d\'alerte en cas d\'erreur', 'PLATFORM_ALERT_EMAIL');
        $ligne(is_link(public_path('storage')) || is_dir(public_path('storage')), 'lien public des logos', 'php artisan storage:link');
        $sauvegardes = glob(storage_path('app/sauvegardes/*.sql.gz*')) ?: [];
        $ligne($sauvegardes !== [] && max(array_map('filemtime', $sauvegardes)) > now()->subDays(2)->getTimestamp(), 'sauvegarde de moins de 2 jours', 'php artisan sauvegarde:base, puis le cron s\'en charge chaque nuit');
        $ligne(filled(config('database.sauvegarde.disque')), 'copie des sauvegardes hors du serveur', 'sudo bash outils/configurer-sauvegarde.sh');
        $libre = @disk_free_space(storage_path()) ?: 0;
        $ligne($libre > 1024 ** 3, 'espace disque (' . round($libre / 1024 ** 3, 1) . ' Go libres)', 'gardez au moins 1 Go');

        $this->newLine();
        $erreurs ? $this->warn("{$erreurs} point(s) à régler.") : $this->info('Prêt pour la production.');

        return $erreurs ? self::FAILURE : self::SUCCESS;
    }
}
