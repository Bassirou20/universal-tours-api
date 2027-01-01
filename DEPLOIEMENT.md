# Mise en production d'Hironda

Ce document liste ce qu'il faut sur le serveur pour que l'API tourne de façon sûre. La commande
`php artisan production:verifier` vérifie la plupart de ces points et dit ce qui manque.

## Serveur

- **PHP 8.3 ou plus** (Laravel 13), avec les extensions `pdo_mysql`, `mbstring`, `zip`, `gd`, `intl`, `bcmath`.
- **MySQL 8 ou MariaDB 10.6+**. La base tourne en « READ COMMITTED » : si le journal binaire est
  activé, il doit être en `binlog_format=ROW` (ou `MIXED`), jamais `STATEMENT`.
- **HTTPS obligatoire** : le site (Vercel) est en https et ne peut pas appeler une API en http.
  Derrière un proxy ou un hébergeur qui fait le https, mettez `TRUSTED_PROXIES=*`.
- Au moins **1 Go libre** sur le disque (sauvegardes, journaux, factures).

## Fichier `.env` de production

```
APP_ENV=production
APP_DEBUG=false
APP_KEY=                       # php artisan key:generate
APP_URL=https://api.votre-domaine.com
TRUSTED_PROXIES=*              # si un proxy fait le https

CORS_ALLOWED_ORIGINS=https://app.votre-domaine.com   # le site, et lui seul

LOG_CHANNEL=stack
LOG_STACK=daily                # un fichier par jour, gardés 14 jours
LOG_LEVEL=warning

MAIL_MAILER=smtp
MAIL_HOST=...
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=noreply@votre-domaine.com
PLATFORM_ALERT_EMAIL=vous@votre-domaine.com   # reçoit les alertes d'erreur

SANCTUM_EXPIRATION=43200       # durée maximale d'une connexion, en minutes (30 jours)
SANCTUM_INACTIVITE_JOURS=14    # déconnexion après 14 jours sans usage

MYSQLDUMP_PATH=mysqldump       # chemin de mysqldump si besoin
SAUVEGARDE_DISQUE=             # rempli par outils/configurer-sauvegarde.sh (voir « Sauvegardes »)

GOOGLE_CLIENT_ID=              # connexion et inscription avec Google (voir plus bas) ; vide = boutons cachés
```

## Connexion avec Google

1. Sur https://console.cloud.google.com : créer un projet « Hironda », puis ouvrir « Google Auth
   Platform » et « Commencer ». Nom de l'application : Hironda ; e-mail d'assistance ; audience
   **Externe** (ni « Interne » ni « Personnel » : ces choix ferment la porte aux agences). Dans
   « Branding », ajouter le domaine `hironda.com`, la page d'accueil `https://hironda.com` et la
   politique `https://hironda.com/confidentialite`. Seuls l'e-mail et le profil sont demandés.
   Puis, dans « Audience », **publier l'application** : tant qu'elle reste « En test », seules
   les adresses inscrites à la main sur la liste peuvent se connecter.
2. « Clients » > « Créer un client » > type **Application Web**. Dans « Origines JavaScript
   autorisées », ajouter l'adresse exacte du site, sans rien après : `https://hironda.com` et
   `https://front-universaltours.vercel.app` (et `http://localhost:5173` + `http://localhost` pour
   travailler en local). Aucune « URI de redirection » n'est nécessaire, et le « code secret »
   que Google affiche ne sert pas ici : ne le copier nulle part.
3. Copier l'ID client (`….apps.googleusercontent.com`) **aux deux endroits** :
   - API : `GOOGLE_CLIENT_ID=` dans `.env`, puis `php artisan config:cache` ;
   - site : `VITE_GOOGLE_CLIENT_ID=` dans Vercel (ou `.env.local` en local), puis recompiler.
4. Vérifier : le bouton « Continuer avec Google » apparaît sur la page de connexion et sur
   l'inscription.

L'ID client n'est pas un secret (il est visible dans la page). L'API vérifie elle-même chaque
jeton Google (signature, application, date, email confirmé) ; un compte existant est retrouvé par
son email et relié à Google à la première connexion. Une adresse inconnue ne crée rien : la
personne est envoyée vers l'inscription.

## Tâches automatiques

Une seule ligne dans le cron du serveur :

```
* * * * * cd /chemin/vers/api && php artisan schedule:run >> /dev/null 2>&1
```

Elle lance : les relances de factures (9 h), le résumé du soir (19 h), le suivi des places de
voyages (chaque heure), les abonnements (8 h), les **rappels avant les départs (8 h 30)**, le
ménage des notifications (dimanche), la **sauvegarde de la base et des pièces (2 h)**, sa
relecture complète (dimanche, 4 h 30) et le ménage des connexions expirées.

Les rappels (`notifications:rappels`) n'ont pas de table à eux : ils sont calculés à la volée
(les échéances lisent la table `facture_echeances`, voir plus bas). L'équipe n'est prévenue que s'il y a du nouveau, et les clients de l'an dernier à relancer
partent le lundi. Pour essayer à la main sur une agence : `php artisan notifications:rappels
--agency=ID` (ajouter `--relances` pour les clients à relancer).

## À chaque mise à jour

L'API d'abord, le site ensuite : le nouveau site a besoin des nouvelles colonnes de la base.

```
php artisan sauvegarde:base      # copie de la base avant de toucher à quoi que ce soit
php artisan down                 # l'API répond « maintenance » pendant la mise à jour
git pull                         # ou toute autre façon d'amener le nouveau code
composer install --no-dev --optimize-autoloader
php artisan config:clear         # les migrations lisent le .env, pas un ancien cache
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan storage:link        # la première fois
php artisan up
php artisan production:verifier
```

Puis le site : Vercel recompile tout seul quand `master` est poussé sur GitHub (sinon, bouton
« Redeploy »). Pour finir, ouvrir `/api/sante`, se connecter, ouvrir une facture et son PDF.

## Première mise à jour d'un serveur resté à la version de mai

Le serveur qui tourne encore la version de GitHub de mai (« Finalisation de la première
version ») a 41 migrations à passer, dont celles des agences. Répété le 2026-12-10 sur une copie
de cette version remplie de données : `php artisan migrate --force` passe d'un coup.

- La commande `sauvegarde:base` n'existe pas encore dans la version de mai : la première fois,
  faire la copie de la base avec `mysqldump` (ou l'outil de l'hébergeur) avant tout le reste.
- **Avant les migrations**, ajouter au `.env` du serveur `SUPER_ADMIN_EMAIL=` suivi de l'email
  du compte qui pilote la plateforme. Ce compte devient super-admin (sans agence). Sans cette
  ligne, personne n'est promu et ce compte reste dans l'agence Universal Tours.
- Si ce compte n'existe pas encore sur le serveur, le créer après les migrations (le mot de passe
  est demandé au clavier, jamais en argument) :
  `sudo -u www-data php artisan plateforme:super-admin adresse@exemple.com`
- La migration `2026_05_27_000002` crée l'agence n° 1 « Universal Tours » (formule Entreprise,
  active) si elle n'existe pas, et y rattache tous les comptes et toutes les données déjà là.
  Le premier administrateur restant devient propriétaire de l'agence, les « employee »
  deviennent « agent ».
- Les anciens événements et leurs forfaits ne sont plus affichés (l'écran Forfaits n'existe plus) :
  les reprendre dans Voyages juste après les migrations, d'abord à blanc pour relire :

  ```
  php artisan voyages:reprendre 1 --simuler
  php artisan voyages:reprendre 1
  ```

  Rien n'est effacé dans les anciennes tables, et la commande peut être relancée sans rien doubler.

## Vitesse

- **OPcache** activé dans le PHP du serveur (`opcache.enable=1`) : PHP garde le code compilé en
  mémoire au lieu de le relire à chaque requête. Avec les `config:cache`, `route:cache` et
  `view:cache` ci-dessus, c'est le réglage qui compte le plus.
- **Compression** gzip activée dans nginx pour `application/json` : une liste de 30 Ko arrive en
  3 Ko. Sur le serveur, `/etc/nginx/conf.d/compression.conf` :
  ```nginx
  gzip_vary on;
  gzip_proxied any;
  gzip_comp_level 5;
  gzip_min_length 1024;
  gzip_types application/json application/javascript text/css text/plain text/xml application/xml image/svg+xml;
  ```
- **HTTP/2** dans le bloc `server` de l'API : `listen 443 ssl http2;` (et `listen [::]:443 ssl http2;`
  s'il existe). Le navigateur envoie tous les appels sur une seule connexion au lieu d'en ouvrir six.
- **php-fpm** (`/etc/php/8.3/fpm/pool.d/www.conf`) : `pm.max_children = 30`,
  `pm.start_servers = 4`, `pm.min_spare_servers = 2`, `pm.max_spare_servers = 8` (environ 50 Mo par
  processus). Avec 5, les appels faisaient la queue dès que quelques agents travaillaient ensemble.
- `config/cors.php` : `max_age` à 7200. Le navigateur garde 2 heures la permission d'appeler l'API
  au lieu de la redemander avant chaque appel. Relancer `config:cache` après un changement.
- `php artisan migrate --force` ajoute les index (agence, date) de la migration
  `2026_12_05_000002_index_vitesse` : les listes et le tableau de bord restent rapides quand les
  tables grossissent. Aucune donnée n'est modifiée.
- Côté site, `vercel.json` demande au navigateur de garder un an les fichiers du dossier
  `assets` : leurs noms changent à chaque nouvelle version, il n'y a donc rien à vider.

## Cachet et signature des agences

- `php artisan migrate --force` ajoute la colonne `cachet_path` (migration
  `2026_12_08_000001_add_cachet_to_agencies`).
- Les cachets sont rangés dans `storage/app/agency-cachets`, **hors du dossier public** : ce
  dossier doit être accessible en écriture par PHP ; `sauvegarde:base` le copie avec les autres
  pièces (comme `storage/app/public` pour les logos). Ne jamais le relier au dossier `public`.
- Le PHP du serveur a besoin de l'extension **GD** (déjà utilisée par les PDF) ; l'extension
  **exif** est conseillée (photos de téléphone remises à l'endroit).
- Les photos peuvent peser 5 Mo : `upload_max_filesize` et `post_max_size` à 8M au moins, et
  `client_max_body_size 8m;` dans nginx.

## Qui a créé chaque fiche

- `php artisan migrate --force` (migration `2026_12_08_000002_ajouter_createur_partout`) ajoute
  la colonne `created_by` aux clients, réservations, factures, demandes de visa, cotations,
  dépenses, fournisseurs, produits et voyages. Elle remplit aussi, pour les fiches déjà là,
  l'auteur que le journal d'activité connaît (première ligne « créé » de la fiche, même agence,
  membre encore présent) ; les autres restent « Non noté ». Rien d'autre n'est modifié.
- À lancer **avant** de mettre en ligne la nouvelle version de l'API : sans la colonne, la
  création d'une fiche échoue.

## Facture du dossier et paiement en plusieurs fois

- `php artisan migrate --force` (migration `2026_12_08_000003_facture_dossier_et_echeances`)
  ajoute : `dossier_id` et `groupe_id` aux factures, `lot` aux paiements, la table
  `facture_echeances`, `plan_paiement` aux départs de voyage, et `dossier_id` aux liens et
  documents de suivi. Les données déjà là ne sont pas modifiées : aucun dossier n'est regroupé
  tant qu'un agent ne clique pas sur « Faire une seule facture ».
- À lancer **avant** de mettre en ligne la nouvelle version de l'API : sans ces colonnes, les
  factures, les paiements, la page de suivi client et les rappels de 8 h 30 (catégorie des
  échéances) échouent.
- Rien n'est envoyé au client automatiquement : les échéances proches ou en retard arrivent dans
  Rappels et dans la notification de 8 h 30, et l'agent écrit lui-même sur WhatsApp. Aucune place
  n'est libérée toute seule.

## TVA au choix de chaque agence

- `php artisan migrate --force` (migration `2026_12_08_000004_tva_par_agence`) ajoute
  `tva_active` (non par défaut) et `tva_taux` (18 par défaut) aux agences, puis `tva_taux` et
  `montant_tva` aux réservations, demandes de visa et factures. La TVA reste coupée pour toutes
  les agences : rien ne change tant qu'une agence ne la coche pas dans ses paramètres.
- À lancer **avant** de mettre en ligne la nouvelle version de l'API : sans ces colonnes, la
  création des ventes, des visas et des factures échoue.
- La TVA porte seulement sur les frais de l'agence. Le taux est figé sur chaque vente : changer
  le taux ou couper la TVA ne touche pas les ventes déjà enregistrées.

## Quatre formules et paiement des abonnements

- Formules depuis le 2026-12-18 : **Basic 15 800** (1 utilisateur actif), **Pro 28 950** (5),
  **Premium 45 900** XOF par mois (10), **Entreprise** sur devis (illimité). Basic s'appelait
  « Standard » et garde la clé `standard` en base. Starter n'existe plus. Si le `.env` du serveur
  contient des lignes `BILLING_PRICE_*`, les corriger ou les retirer (sinon elles l'emportent).
- Une agence qui a déjà plus d'utilisateurs que sa formule les garde, mais ne peut plus en ajouter.
- `php artisan migrate --force` (migration `2026_12_09_000001_retirer_formule_starter`) passe les
  agences encore en Starter en Basic, avec la même échéance, et le note dans leur journal.
  Elles paieront le prix Basic au prochain renouvellement. L'historique des paiements n'est
  pas modifié.
- `BILLING_PROVIDER=paydunya` est obligatoire en production : avec `fake`, le paiement en ligne
  est refusé (aucune formule ne peut changer sans paiement). `php artisan production:verifier`
  contrôle le fournisseur, les clés, le mode `live` et l'adresse de confirmation en https.
- L'adresse de confirmation publique n'accepte plus que PayDunya (`/api/billing/webhook/paydunya`)
  et n'active une formule qu'après avoir revérifié le paiement auprès de PayDunya.
- Le super-admin est prévenu dans sa cloche à chaque étape (paiement lancé, reçu, non abouti,
  changement de formule, demande Entreprise) ; chaque étape est aussi notée dans le journal de
  l'agence (action « abonnement »).
- **Dossiers client et lien de suivi = Pro, Premium et Entreprise** (et l'essai). Réglé dans `config/billing.php` : faire
  `php artisan config:cache` et `php artisan route:cache` après la mise en ligne.
  Avant de déployer, regarder en production les agences payantes :
  - plus d'utilisateurs actifs que leur formule : leurs comptes continuent de marcher, mais elles ne peuvent plus
    en ajouter (ni en réactiver) tant qu'elles n'en désactivent pas ou ne changent pas de formule ;
  - en Basic, des dossiers ou des liens de suivi : rien n'est effacé, mais le menu Dossiers disparaît et les
    liens déjà envoyés répondent « plus actif » au client. Tout revient si l'agence passe en Pro.
    Une facture unique de dossier déjà faite reste une facture normale, payable dans Factures.

## Nouveau nom : Hironda (ancien nom Itinéo)

- `.env` du serveur : `APP_NAME=Hironda` (nom de l'expéditeur et du pied des e-mails) et, si la
  ligne existe, `PAYDUNYA_STORE_NAME="Hironda"` (nom affiché sur la page de paiement PayDunya).
  Puis `php artisan config:cache`.
- Le logo des e-mails est `public/email/hironda-logo.png`. L'ancien `itineo-logo.png` reste en
  place pour les e-mails déjà envoyés.
- Hors du code, à changer à la main : le nom de l'application sur l'écran de consentement Google
  (Google Cloud, « Écran de consentement OAuth »), le nom de la boutique dans le tableau de bord
  PayDunya, et le titre du projet sur Vercel si besoin.
- Les pages publiques citent `contact@hironda.com` et `https://hironda.com` : réserver le domaine
  `hironda.com` et créer cette adresse avant la mise en ligne.
- Les téléphones où l'appli est déjà installée gardent parfois l'ancienne icône quelques jours ;
  la désinstaller puis la réinstaller depuis `/installer` affiche tout de suite la nouvelle.

## Sauvegardes

Chaque nuit à 2 h, `php artisan sauvegarde:base` écrit dans `storage/app/sauvegardes`, chiffrées
avec `APP_KEY` et gardées 14 jours :

- la base : `<base>-<date>.sql.gz.chiffre` ;
- les pièces (documents des clients, logos, cachets, photos, affiches) :
  `pieces-<date>-<empreinte>.zip.chiffre`, refaites seulement si un fichier a changé, et au moins
  une fois par semaine. Tout `storage/app` est pris, sauf `sauvegardes` et `imports`.

**Une sauvegarde sur le même serveur ne protège pas d'une panne du serveur.** Elle part donc aussi
vers un espace extérieur ; une nuit ratée est rattrapée la suivante. Chaque dimanche,
`sauvegarde:verifier` rapporte les dernières copies et les ouvre en entier. Tout échec est écrit
dans le journal et envoyé à `PLATFORM_ALERT_EMAIL`.

### Brancher l'espace extérieur (Backblaze B2)

1. Créer un compte sur backblaze.com (région **EU Central**, elle ne se change plus ensuite) et y
   activer la double vérification.
2. « Buckets » > « Create a Bucket » : nom au choix, **Private**, **Object Lock : Enable**.
3. Dans les réglages « Object Lock » de l'espace : durée par défaut **30 jours**. Pendant ce temps,
   personne ne peut effacer une copie, même avec la clé du serveur.
4. « Lifecycle Settings » > « Use custom lifecycle rules » : préfixe vide, cacher **60** jours après
   l'envoi, effacer **1** jour après. Sans cette règle, les copies s'accumulent sans fin.
5. « Application Keys » > « Add a New Application Key » : accès limité à cet espace, « Read and
   Write ». La clé n'est montrée qu'une fois.
6. Sur le serveur : `sudo bash outils/configurer-sauvegarde.sh`. Il demande l'adresse (« Endpoint »),
   le nom de l'espace et la clé, fait le premier envoi, relit les copies et vérifie le verrou. Si
   l'envoi échoue, les réglages d'avant sont remis.

Garder hors du serveur, au même endroit sûr : `APP_KEY` et les accès au compte Backblaze. Sans
`APP_KEY`, aucune copie n'est lisible.

### Restaurer

```
php artisan sauvegarde:ouvrir                         # liste des copies, du serveur et de l'extérieur
php artisan sauvegarde:ouvrir <copie>.sql.gz.chiffre --vers=/tmp/base.sql.gz
gunzip < /tmp/base.sql.gz | mysql -u ... -p nom_de_la_base
php artisan sauvegarde:ouvrir pieces-<...>.zip.chiffre --vers=/tmp/pieces.zip
unzip /tmp/pieces.zip -d storage/app                  # puis : chown -R www-data:www-data storage/app
rm /tmp/base.sql.gz /tmp/pieces.zip                   # ces deux fichiers sont lisibles par tous
```

Serveur perdu : installer l'API sur un nouveau serveur, remettre dans le `.env` la **même**
`APP_KEY` et les lignes `SAUVEGARDE_*`, puis suivre les commandes ci-dessus.

## Surveillance

- `GET /api/sante` répond `{"ok":true,"base":true}` : à brancher sur un service de surveillance
  (UptimeRobot, etc.) pour être prévenu si l'API ou la base tombe.
- Une erreur inattendue envoie un e-mail à `PLATFORM_ALERT_EMAIL` (une fois par erreur toutes
  les 30 minutes). Le détail est dans `storage/logs`.

### Alertes Sentry (région UE)

Compte Sentry créé dans la région **European Union (EU)** (définitif), deux projets : « Laravel »
pour l'API, « React » pour le site. Sans DSN, rien ne part.

- **API** : `sudo bash outils/configurer-sentry.sh` (le DSN se colle, invisible ; une erreur d'essai
  part, sinon les réglages d'avant sont remis). La sauvegarde de nuit est suivie sous le nom
  `sauvegarde-de-nuit` (alerte si elle échoue ou ne passe pas).
- **Site** : variable Vercel `VITE_SENTRY_DSN` (DSN du projet React), puis redéployer. Pour des
  alertes lisibles (facultatif) : `SENTRY_ORG`, `SENTRY_PROJECT` et `SENTRY_AUTH_TOKEN` (secret)
  dans Vercel ; les cartes du code partent chez Sentry et sont effacées du site.
- **Disponibilité** : dans Sentry, Alerts > Uptime Monitor sur `https://api.hironda.com/api/sante`
  (répond 503 si la base est tombée).
- Rien des clients ne part : ni corps des requêtes, ni cookies, ni en-têtes de connexion, ni valeurs
  SQL ; e-mails, numéros et jetons masqués (`config/sentry.php`, `App\Support\SentryFiltre`,
  `src/lib/sentry.ts` du site). La CSP du site autorise `https://*.ingest.de.sentry.io`.

## Démo vidéo

Le site propose « Demander une démo » : l'API envoie un lien personnel par e-mail (30 jours) et sert
elle-même la vidéo. Le fichier n'est pas dans Git : le déposer dans `storage/demo/hironda-visite.mp4`
(lisible par `www-data`), ou indiquer un autre chemin avec `DEMO_VIDEO=` dans `.env`. Sans lui, la page
dit que la vidéo n'est pas disponible et l'erreur est notée dans `storage/logs`. Durée du lien et durée
annoncée dans l'e-mail : `config/demo.php`.

## Site (Vercel)

Dans les variables d'environnement du projet Vercel : `VITE_API_BASE_URL=https://api.votre-domaine.com/api`.
Sans elle, la compilation de production s'arrête avec un message clair.
Pour les boutons Google : `VITE_GOOGLE_CLIENT_ID=` (le même ID client que l'API, voir plus haut).

Appli installable : `public/manifest.webmanifest`, `public/sw.js`, `public/hors-ligne.html` et
`public/icons/`. Le site doit être servi en **HTTPS** (Vercel le fait). `vercel.json` interdit de
garder `sw.js` en cache, pour que chaque mise en ligne soit prise tout de suite. Le service
worker ne garde aucun fichier de l'appli, seulement la page « Pas de connexion internet ».

## Tests

Les tests utilisent leur propre base, `universal_tours_test`, jamais la base de travail :

```
php artisan tests:preparer-base   # une fois, ou pour repartir de zéro
php artisan test
```
