#!/usr/bin/env bash
# Branche l'envoi des sauvegardes vers un espace extérieur (Backblaze B2 ou compatible S3).
# À lancer sur le serveur :  sudo bash outils/configurer-sauvegarde.sh
# La clé se colle au clavier : elle ne s'affiche pas et n'entre dans aucun historique.
set -u
cd "$(dirname "$0")/.." || exit 1
ENVF=.env
[ "$(id -u)" = 0 ] || { echo "Relancez avec sudo : sudo bash outils/configurer-sauvegarde.sh"; exit 1; }
[ -f "$ENVF" ] || { echo "Fichier .env introuvable."; exit 1; }

artisan() { sudo -u www-data php artisan "$@"; }
nettoyer() { printf '%s' "$1" | tr -d '[:space:]"'"'"; }

echo
echo "Sauvegardes hors du serveur"
echo "Collez chaque valeur, puis appuyez sur Entrée. Ctrl+C pour abandonner : rien n'est changé avant la fin."
echo
read -rp "1. Endpoint de l'espace (exemple : s3.eu-central-003.backblazeb2.com) : " adresse
read -rp "2. Nom de l'espace (bucket) : " espace
read -rp "3. keyID : " cle_id
read -rsp "4. applicationKey (elle reste invisible) : " cle; echo
read -rp "5. E-mail qui reçoit les alertes (Entrée pour ne rien changer) : " email

adresse=$(nettoyer "$adresse"); adresse=${adresse#http://}; adresse=${adresse#https://}; adresse=${adresse%%/*}
espace=$(nettoyer "$espace"); cle_id=$(nettoyer "$cle_id"); cle=$(nettoyer "$cle"); email=$(nettoyer "$email")
for v in "$adresse" "$espace" "$cle_id" "$cle"; do
    [ -n "$v" ] || { echo; echo "Une valeur est vide : rien n'a été changé. Relancez quand vous avez les quatre."; exit 1; }
done
case $adresse in *.*) ;; *) echo "« $adresse » ne ressemble pas à une adresse : rien n'a été changé."; exit 1 ;; esac
if [ -n "$email" ]; then
    case $email in *?@?*.?*) ;; *) echo "« $email » n'est pas une adresse e-mail : rien n'a été changé."; exit 1 ;; esac
fi

avant=$(cat "$ENVF")
# Réécrit sur place : le fichier garde son propriétaire et ses droits
remettre() { printf '%s\n' "$avant" > "$ENVF"; artisan config:cache >/dev/null 2>&1; unset cle avant; }
trap 'echo; remettre; echo "Abandonné : les réglages d avant sont remis."; exit 1' INT TERM
retirees='SAUVEGARDE_(DISQUE|ENDPOINT|BUCKET|CLE_ID|CLE)='
[ -n "$email" ] && retirees="($retirees|PLATFORM_ALERT_EMAIL=)"
{
    printf '%s\n' "$avant" | grep -vE "^$retirees"
    printf 'SAUVEGARDE_DISQUE=sauvegarde\nSAUVEGARDE_ENDPOINT="https://%s"\nSAUVEGARDE_BUCKET="%s"\nSAUVEGARDE_CLE_ID="%s"\nSAUVEGARDE_CLE="%s"\n' "$adresse" "$espace" "$cle_id" "$cle"
    [ -n "$email" ] && printf 'PLATFORM_ALERT_EMAIL="%s"\n' "$email"
} > "$ENVF"
unset cle

echo; echo "Premier envoi…"
if ! artisan config:cache >/dev/null || ! artisan sauvegarde:base; then
    remettre
    echo; echo "L'envoi n'a pas marché : les réglages d'avant sont remis. Vérifiez la valeur citée ci-dessus, puis relancez."
    exit 1
fi
trap - INT TERM
unset avant
echo; echo "Relecture de ce qui vient de partir…"
if artisan sauvegarde:verifier --verrou; then
    echo; echo "Terminé : les copies partent chaque nuit à 2 h et sont relues chaque dimanche."
else
    echo; echo "Les copies partent, mais un point est à corriger : lisez la ligne ci-dessus, puis relancez"
    echo "sudo -u www-data php artisan sauvegarde:verifier --verrou"
    exit 1
fi
