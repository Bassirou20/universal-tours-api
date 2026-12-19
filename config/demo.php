<?php

/*
 * Démo vidéo envoyée par e-mail aux agences qui la demandent.
 * La vidéo n'est ni dans Git ni dans storage/app (qui est copié chaque nuit) : à déposer sur le serveur.
 */
return [
    'video' => env('DEMO_VIDEO', storage_path('demo/hironda-visite.mp4')),
    'jours' => 30,
    'duree' => '3 min 39',
];
