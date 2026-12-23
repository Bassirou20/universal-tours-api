#!/usr/bin/env bash
# Branche les alertes d'erreur Sentry (région UE) sur l'API.
# À lancer sur le serveur :  sudo bash outils/configurer-sentry.sh
# L'adresse « DSN » se colle au clavier : elle ne s'affiche pas et n'entre dans aucun historique.
set -u
cd "$(dirname "$0")/.." || exit 1
ENVF=.env
[ "$(id -u)" = 0 ] || { echo "Relancez avec sudo : sudo bash outils/configurer-sentry.sh"; exit 1; }
[ -f "$ENVF" ] || { echo "Fichier .env introuvable."; exit 1; }

artisan() { sudo -u www-data php artisan "$@"; }

echo
echo "Alertes d'erreur Sentry"
echo "Dans Sentry : projet de l'API > Settings > Client Keys (DSN). Collez la valeur, puis Entrée."
echo
read -rsp "DSN (il reste invisible) : " dsn; echo
dsn=$(printf '%s' "$dsn" | tr -d '[:space:]"'"'")

case $dsn in
    https://*@*.ingest.de.sentry.io/*) ;;
    https://*@*.ingest.sentry.io/* | https://*@*.ingest.us.sentry.io/*)
        echo "Ce compte Sentry garde les données aux États-Unis : rien n'a été changé."
        echo "Créez le compte en choisissant la région « European Union (EU) », puis relancez."
        exit 1 ;;
    *)
        echo "Ce n'est pas un DSN Sentry (https://…@….ingest.de.sentry.io/…) : rien n'a été changé."
        exit 1 ;;
esac

avant=$(cat "$ENVF")
# Réécrit sur place : le fichier garde son propriétaire et ses droits
remettre() { printf '%s\n' "$avant" > "$ENVF"; artisan config:cache >/dev/null 2>&1; unset dsn avant; }
trap 'echo; remettre; echo "Abandonné : les réglages d avant sont remis."; exit 1' INT TERM
{
    printf '%s\n' "$avant" | grep -vE '^SENTRY_LARAVEL_DSN='
    printf 'SENTRY_LARAVEL_DSN="%s"\n' "$dsn"
} > "$ENVF"

echo "Envoi d'une erreur d'essai…"
if ! artisan config:cache >/dev/null || ! artisan sentry:test >/dev/null 2>&1; then
    remettre
    echo "L'essai n'est pas parti : les réglages d'avant sont remis. Vérifiez le DSN, puis relancez."
    exit 1
fi
trap - INT TERM
unset dsn avant
systemctl reload php8.3-fpm
echo
echo "Terminé : une erreur d'essai vient d'arriver dans Sentry. Les vraies erreurs de l'API y arrivent"
echo "désormais, et la sauvegarde de nuit y est suivie (« sauvegarde-de-nuit », dès la prochaine nuit)."
