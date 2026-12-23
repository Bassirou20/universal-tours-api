<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Scan des factures impayées échues — chaque jour à 09h00
        $schedule->command('notifications:scan-overdue --days=7')
            ->dailyAt('09:00')
            ->withoutOverlapping();

        // Rappels avant les départs (et le lundi, clients de l'an dernier à relancer) : 08h30
        $schedule->command('notifications:rappels')
            ->dailyAt('08:30')
            ->withoutOverlapping();

        // Tâches prévues à une heure précise : rappel par e-mail 30 minutes avant
        $schedule->command('taches:heure')
            ->everyFiveMinutes()
            ->withoutOverlapping();

        // Récap quotidien — chaque jour à 19h00
        $schedule->command('notifications:daily-summary')
            ->dailyAt('19:00')
            ->withoutOverlapping();

        // Places de voyage gardées sans acompte : chaque heure
        $schedule->command('voyages:scan-places')
            ->hourly()
            ->withoutOverlapping();

        // Ménage des anciennes notifications — chaque dimanche à 03h00
        $schedule->command('notifications:prune')
            ->weeklyOn(0, '03:00')
            ->withoutOverlapping();

        // Cycle de vie des abonnements (rappels + rétrogradation) — chaque jour à 08h00
        $schedule->command('subscriptions:scan')
            ->dailyAt('08:00')
            ->withoutOverlapping();

        // Cotations envoyées dont la validité est passée
        $schedule->command('cotations:expirer')
            ->dailyAt('00:30')
            ->withoutOverlapping();

        // Base et pièces des clients chaque nuit, gardées 14 jours (et copiées ailleurs si SAUVEGARDE_DISQUE)
        $schedule->command('sauvegarde:base')
            ->dailyAt('02:00')
            ->withoutOverlapping()
            // Sentry prévient si la sauvegarde échoue ou ne passe pas (rien sans SENTRY_LARAVEL_DSN)
            ->sentryMonitor('sauvegarde-de-nuit', checkInMargin: 30, maxRuntime: 60);

        // Les dernières copies sont rapportées et relues en entier chaque dimanche
        $schedule->command('sauvegarde:verifier')
            ->weeklyOn(0, '04:30')
            ->withoutOverlapping();

        // Connexions expirées : effacées
        $schedule->command('sanctum:prune-expired --hours=24')
            ->dailyAt('03:30');

        // Battement : `production:verifier` sait ainsi que le cron tourne
        $schedule->call(fn () => \Illuminate\Support\Facades\Cache::forever('planificateur:dernier', now()))
            ->everyMinute()
            ->name('battement');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
