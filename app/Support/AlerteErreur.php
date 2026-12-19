<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * En production, une erreur inattendue prévient la plateforme par e-mail : une seule fois
 * par erreur toutes les 30 minutes, jamais pendant la requête de l'utilisateur.
 */
class AlerteErreur
{
    public static function signaler(Throwable $e): void
    {
        $dest = config('services.platform.alert_email');
        if (! app()->isProduction() || ! $dest) {
            return;
        }
        $cle = 'alerte-erreur:' . sha1(get_class($e) . $e->getFile() . $e->getLine());
        if (! Cache::add($cle, 1, now()->addMinutes(30))) {
            return;
        }
        $texte = implode("\n", [
            'Erreur sur ' . config('app.url') . ' le ' . now()->format('d/m/Y H:i'),
            '',
            'Code montré à l\'utilisateur : ' . ErreurClaire::reference($e),
            get_class($e) . ' : ' . mb_substr($e->getMessage(), 0, 500),
            $e->getFile() . ':' . $e->getLine(),
            'Adresse : ' . (request()?->method() ?? '') . ' ' . (request()?->path() ?? 'commande'),
            '',
            'Détail complet dans storage/logs. Les erreurs identiques des 30 prochaines minutes ne sont pas renvoyées.',
        ]);
        // « always » : sans lui, Laravel abandonne l'envoi quand la requête ou la commande échoue
        defer(function () use ($dest, $texte, $e) {
            try {
                Mail::raw($texte, fn ($m) => $m->to($dest)->subject('[Hironda] Erreur : ' . class_basename($e)));
            } catch (Throwable) {
                // Pas d'alerte sur l'alerte
            }
        }, always: true);
    }
}
