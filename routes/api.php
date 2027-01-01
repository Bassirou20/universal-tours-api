<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\ClientController;
use App\Http\Controllers\API\ComptabiliteController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\API\DepenseController;
use App\Http\Controllers\API\ProduitController;
use App\Http\Controllers\API\ReservationController;
use App\Http\Controllers\API\FactureController;
use App\Http\Controllers\API\ForfaitController;
use App\Http\Controllers\API\PaiementController;
use App\Http\Controllers\API\FournisseurController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\ActivityLogController;
use App\Http\Controllers\API\AvoirController;
use App\Http\Controllers\API\InscriptionController;
use App\Http\Controllers\API\NotificationController;
use App\Http\Controllers\API\RappelController;
use App\Http\Controllers\API\VoyageAfficheController;
use App\Http\Controllers\API\VoyageController;
use App\Http\Controllers\API\ProductionController;
use App\Http\Controllers\API\VoyageDepartController;
use App\Http\Controllers\API\AccessRequestController;
use App\Http\Controllers\API\AccesSupportController;
use App\Http\Controllers\API\DemoController;
use App\Http\Controllers\API\AgencyController;
use App\Http\Controllers\API\SuperAdminController;
use App\Http\Controllers\API\SignupController;
use App\Http\Controllers\API\BillingController;
use App\Http\Controllers\API\EvisaDocumentController;
use App\Http\Controllers\API\CotationController;
use App\Http\Controllers\API\DemandeVisaController;
use App\Http\Controllers\API\DoubleVerificationController;
use App\Http\Controllers\API\SearchController;
use App\Http\Controllers\API\SuiviController;
use App\Http\Controllers\API\SuiviPublicController;

// =========================
// Public
// =========================
Route::post('login', [AuthController::class, 'login']);
Route::post('login/double', [AuthController::class, 'loginDouble'])->middleware('throttle:15,1');
// Connexion avec Google : jeton vérifié auprès de Google, limité comme les essais de connexion
Route::post('auth/google', [AuthController::class, 'google'])->middleware('throttle:10,1');

// Surveillance : l'API et la base répondent (rien d'autre n'est dit)
Route::get('sante', function () {
    try {
        \Illuminate\Support\Facades\DB::select('select 1');
        $base = true;
    } catch (\Throwable) {
        $base = false;
    }

    return response()->json(['ok' => $base, 'base' => $base], $base ? 200 : 503);
})->middleware('throttle:30,1');
// Pas de rafale d'e-mails ni d'essais de jetons de réinitialisation
Route::middleware('throttle:5,1')->group(function () {
    Route::post('password/forget', [AuthController::class, 'sendResetLink']);
    Route::post('password/reset', [AuthController::class, 'resetPassword']);
});

// Demande d'accès depuis la landing page (3 demandes par 10 min côté controller ; les essais refusés
// comptent ici, pour qu'on ne puisse pas sonder une liste d'adresses)
Route::post('access-requests', [AccessRequestController::class, 'store'])->middleware('throttle:10,1,acces');

// ── Démo vidéo (PUBLIC) : demandée sur le site, ouverte par le lien personnel reçu par e-mail ──
Route::post('demo', [DemoController::class, 'demander'])->middleware('throttle:5,1,demo');
Route::get('demo/{token}', [DemoController::class, 'ouvrir'])->middleware('throttle:60,1,demo-page');
Route::get('demo/{token}/video', [DemoController::class, 'video'])->middleware('throttle:240,1,demo-video');

// ── Auto-inscription d'une nouvelle agence (PUBLIC, rate-limited) ──
// La création d'agence est strictement limitée (5/min/IP) : c'est l'action
// coûteuse (transaction + données démo + alerte plateforme).
Route::middleware('throttle:5,1')->group(function () {
    Route::post('signup',                [SignupController::class, 'signup']);
    Route::post('signup/google',         [SignupController::class, 'signupGoogle']);
});
// Les helpers temps réel (disponibilité email/préfixe) ont leur propre budget
// pour ne pas affamer le signup quand l'utilisateur tape — tout en restant
// bornés (anti-énumération de comptes) : 10/min/IP.
Route::middleware('throttle:10,1')->group(function () {
    Route::post('signup/check-email',    [SignupController::class, 'checkEmail']);
    Route::post('signup/check-prefix',   [SignupController::class, 'checkPrefix']);
});
Route::get('verify-email/{token}',       [SignupController::class, 'verifyEmail']);

// ── Suivi client par lien secret (PUBLIC, sans compte) ──
// Chaque route est enfermée dans l'agence du dossier par `lien.suivi`.
// Le client ouvre le PDF reçu sur WhatsApp, sans compte (lien signé, limité dans le temps)
Route::get('d/{jeton}', [\App\Http\Controllers\API\DocumentPartageController::class, 'ouvrir'])->middleware('throttle:30,1,document');

Route::prefix('suivi/{token}')->middleware(['throttle:60,1,suivi', 'lien.suivi'])->group(function () {
    Route::get('/',                          [SuiviPublicController::class, 'show']);
    Route::get('factures/{id}/pdf',          [SuiviPublicController::class, 'facture'])->whereNumber('id');
    Route::get('paiements/{id}/recu',        [SuiviPublicController::class, 'recu'])->whereNumber('id');
    Route::get('documents/{id}',             [SuiviPublicController::class, 'document'])->whereNumber('id');
    Route::middleware('throttle:15,1,suivi-envoi')->group(function () {
        Route::post('justificatifs',         [SuiviPublicController::class, 'justificatif']);
        Route::post('pieces',                [SuiviPublicController::class, 'piece']);
    });
});

// ── Proposition ouverte par le client (PUBLIC, sans compte) : programme, prix total, accord, question ──
Route::prefix('proposition/{token}')->middleware(['throttle:60,1,proposition', 'lien.proposition'])->group(function () {
    Route::get('/',      [\App\Http\Controllers\API\PropositionPubliqueController::class, 'show']);
    Route::get('photo',  [\App\Http\Controllers\API\PropositionPubliqueController::class, 'photo']);
    // Photos des jours du programme
    Route::get('photos/{nom}', [\App\Http\Controllers\API\PropositionPubliqueController::class, 'photoDuJour']);
    Route::get('pdf',    [\App\Http\Controllers\API\PropositionPubliqueController::class, 'pdf']);
    Route::middleware('throttle:10,1,proposition-reponse')->group(function () {
        Route::post('accepter',  [\App\Http\Controllers\API\PropositionPubliqueController::class, 'accepter']);
        Route::post('questions', [\App\Http\Controllers\API\PropositionPubliqueController::class, 'question']);
    });
});

// refresh devrait être dans auth:sanctum (sinon $request->user() = null)
Route::middleware(['auth:sanctum'])->post('refresh', [AuthController::class, 'refresh']);
Route::middleware(['auth:sanctum', 'throttle:20,1'])->post('session/cookie', [AuthController::class, 'versCookie']);


// =========================
// Authenticated
// =========================
// `tenant` est appliqué APRÈS auth:sanctum : il a besoin du user authentifié
// pour résoudre l'agence courante (et la stocker dans App\Support\Tenant).
Route::middleware(['auth:sanctum', 'tenant', 'mdp.definitif', 'subscription', 'verified.email', 'profil.comptable'])->group(function () {

    // Recherche globale (palette Ctrl+K)
    Route::get('search', SearchController::class)->middleware('throttle:120,1');

    // session user
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('password/change', [AuthController::class, 'changePassword']);
    Route::put('profile', [AuthController::class, 'updateProfile']);
    // Photo de profil de la personne connectée
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('me/photo',   [AuthController::class, 'uploadPhoto']);
        Route::delete('me/photo', [AuthController::class, 'deletePhoto']);
    });

    // Renvoi de l'email de vérification (rate-limit : 3 essais / minute)
    Route::middleware('throttle:3,1')
        ->post('email/resend-verification', [AuthController::class, 'resendVerificationEmail']);

    // Sessions actives (Phase 3 sécurité)
    Route::get('me/sessions',          [AuthController::class, 'sessions']);
    Route::delete('me/sessions/{id}',  [AuthController::class, 'revokeSession']);
    Route::delete('me/sessions',       [AuthController::class, 'revokeAllOtherSessions']);

    // Double vérification de son compte (code d'une application après le mot de passe)
    Route::get('double-verification',            [DoubleVerificationController::class, 'show']);
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('double-verification',           [DoubleVerificationController::class, 'preparer']);
        Route::post('double-verification/confirmer', [DoubleVerificationController::class, 'confirmer']);
        Route::post('double-verification/codes',     [DoubleVerificationController::class, 'codes']);
        Route::delete('double-verification',         [DoubleVerificationController::class, 'destroy']);
    });

    // Notifications (in-app)
    Route::get('notifications',                   [NotificationController::class, 'index']);
    Route::get('notifications/unread-count',      [NotificationController::class, 'unreadCount']);
    Route::get('notifications/compteurs',         [NotificationController::class, 'compteurs']);
    Route::post('notifications/lot',              [NotificationController::class, 'lot']);
    Route::get('notifications/{id}',              [NotificationController::class, 'show'])->whereNumber('id');
    Route::post('notifications/{id}/read',        [NotificationController::class, 'markAsRead'])->whereNumber('id');
    Route::post('notifications/{id}/unread',      [NotificationController::class, 'markAsUnread'])->whereNumber('id');
    Route::post('notifications/mark-all-read',    [NotificationController::class, 'markAllAsRead']);
    Route::post('notifications/clear-read',       [NotificationController::class, 'clearRead']);
    Route::delete('notifications/{id}',           [NotificationController::class, 'destroy'])->whereNumber('id');

    // Clients
    // Avant la ressource : « export » ne doit pas être lu comme un id de client
    Route::get('clients/export', [ClientController::class, 'export'])->middleware('journal:liste des clients');
    Route::get('clients/verifier', [ClientController::class, 'verifier']);
    Route::get('clients/doublons', [ClientController::class, 'doublons']);
    Route::post('clients/doublons/ignorer', [ClientController::class, 'ignorerDoublon']);
    Route::post('clients/{client}/fusionner', [ClientController::class, 'fusionner'])->middleware('role:owner,admin,super_admin');
    Route::apiResource('clients', ClientController::class);
    Route::post('clients/import', [ClientController::class, 'import']);
    Route::post('clients/import-excel', [ClientController::class, 'importExcel']);
    Route::get('clients/{client}/reservations', [ClientController::class, 'reservations']);
    Route::get('clients/{client}/resume', [ClientController::class, 'resume']);
    // Envoyer un message (modèle ou texte libre) par e-mail au client, au nom de l'agence
    Route::get('clients/{client}/signataire', [\App\Http\Controllers\API\EmailClientController::class, 'signataire']);
    Route::post('clients/{client}/email', [\App\Http\Controllers\API\EmailClientController::class, 'envoyer'])->middleware('throttle:30,1');
    // Documents qui accompagnent un message WhatsApp : lien public et PDF à joindre
    Route::post('documents/liens', [\App\Http\Controllers\API\DocumentPartageController::class, 'liens'])->middleware('throttle:30,1');

    // Tâches de l'équipe : tous les membres
    Route::apiResource('taches', \App\Http\Controllers\API\TacheController::class)->except(['show'])->parameters(['taches' => 'tache']);
    Route::post('taches/{tache}/faite', [\App\Http\Controllers\API\TacheController::class, 'faite']);
    Route::post('taches/{tache}/fichiers', [\App\Http\Controllers\API\TacheFichierController::class, 'store'])->middleware('throttle:30,1');
    Route::get('taches/{tache}/fichiers/{fichier}', [\App\Http\Controllers\API\TacheFichierController::class, 'show']);
    Route::delete('taches/{tache}/fichiers/{fichier}', [\App\Http\Controllers\API\TacheFichierController::class, 'destroy']);

    // Produits
    Route::get('produits/export', [ProduitController::class, 'export'])->middleware('journal:hôtels et véhicules');
    Route::apiResource('produits', ProduitController::class);
    Route::post('produits/import', [ProduitController::class, 'import']);

    // Forfaits  (mets-le ici si employees doivent y accéder)
    Route::apiResource('forfaits', ForfaitController::class);

    // Demandes de visa : dossier, demandeurs (photo, décision), pièces, facture
    Route::apiResource('demandes-visa', DemandeVisaController::class)->parameters(['demandes-visa' => 'demande']);
    Route::patch('demandes-visa/{demande}/statut', [DemandeVisaController::class, 'statut']);
    Route::post('demandes-visa/{demande}/encaisser', [DemandeVisaController::class, 'encaisser']);
    Route::patch('demandes-visa/{demande}/demandeurs/{demandeur}', [DemandeVisaController::class, 'demandeurUpdate']);
    Route::patch('demandes-visa/{demande}/demandeurs/{demandeur}/decision', [DemandeVisaController::class, 'decision']);
    Route::post('demandes-visa/{demande}/demandeurs/{demandeur}/photo', [DemandeVisaController::class, 'photo']);
    Route::get('demandes-visa/{demande}/demandeurs/{demandeur}/photo', [DemandeVisaController::class, 'photoShow']);
    Route::delete('demandes-visa/{demande}/demandeurs/{demandeur}/photo', [DemandeVisaController::class, 'photoDestroy']);
    Route::get('demandes-visa/{demande}/documents', [DemandeVisaController::class, 'documents']);
    Route::post('demandes-visa/{demande}/documents', [DemandeVisaController::class, 'documentStore']);

    // Voyages (programmes, départs, inscriptions), séparés des réservations
    Route::apiResource('voyages', VoyageController::class)->parameters(['voyages' => 'voyage']);
    Route::post('voyages/{voyage}/departs', [VoyageDepartController::class, 'store']);
    Route::post('voyages/{voyage}/affiches', [VoyageAfficheController::class, 'store']);
    Route::patch('affiches/{affiche}', [VoyageAfficheController::class, 'update']);
    Route::delete('affiches/{affiche}', [VoyageAfficheController::class, 'destroy']);
    Route::get('affiches/{affiche}/fichier', [VoyageAfficheController::class, 'fichier']);
    Route::get('departs', [VoyageDepartController::class, 'index']);
    Route::get('departs/{depart}', [VoyageDepartController::class, 'show']);
    Route::put('departs/{depart}', [VoyageDepartController::class, 'update']);
    Route::delete('departs/{depart}', [VoyageDepartController::class, 'destroy']);
    Route::post('departs/{depart}/annuler', [VoyageDepartController::class, 'annuler']);
    Route::get('departs/{depart}/liste', [VoyageDepartController::class, 'liste']);
    // Production : prestations à réserver, bons d'échange, carnets et participants
    Route::get('departs/{depart}/participants', [ProductionController::class, 'participants']);
    Route::post('departs/{depart}/prestations', [ProductionController::class, 'store']);
    Route::post('departs/{depart}/prestations/statut', [ProductionController::class, 'statuer']);
    Route::post('departs/{depart}/prestations/reprendre', [ProductionController::class, 'reprendre']);
    Route::put('prestations/{prestation}', [ProductionController::class, 'update']);
    Route::delete('prestations/{prestation}', [ProductionController::class, 'destroy']);
    Route::post('prestations/{prestation}/bon', [ProductionController::class, 'emettreBon']);
    Route::get('prestations/{prestation}/bon', [ProductionController::class, 'bon']);
    Route::get('inscriptions/{inscription}/carnet', [ProductionController::class, 'carnet']);
    Route::apiResource('inscriptions', InscriptionController::class)->only(['index', 'store', 'show', 'update'])->parameters(['inscriptions' => 'inscription']);
    Route::post('inscriptions/{inscription}/confirmer', [InscriptionController::class, 'confirmer']);
    Route::post('inscriptions/{inscription}/deplacer', [InscriptionController::class, 'deplacer']);
    Route::post('inscriptions/{inscription}/annuler', [InscriptionController::class, 'annuler']);
    Route::post('inscriptions/{inscription}/encaisser', [InscriptionController::class, 'encaisser']);

    // Dossiers clients : regrouper les achats d'un client pour un même voyage (rien ne change pour l'argent).
    // Formule Pro et plus (module « dossiers ») : une facture unique déjà faite reste une facture
    // ordinaire, payable et visible dans Factures, même si l'agence repasse en Basic.
    Route::middleware('plan:dossiers')->group(function () {
        Route::get('dossiers/suggestions', [\App\Http\Controllers\API\DossierController::class, 'suggestions']);
        Route::post('dossiers/suggestions/ignorer', [\App\Http\Controllers\API\DossierController::class, 'ignorer']);
        Route::apiResource('dossiers', \App\Http\Controllers\API\DossierController::class);
        Route::get('dossiers/{dossier}/carnet', [ProductionController::class, 'carnetDossier']);
        Route::get('dossiers/{dossier}/a-ajouter', [\App\Http\Controllers\API\DossierController::class, 'candidats']);
        Route::post('dossiers/{dossier}/elements', [\App\Http\Controllers\API\DossierController::class, 'ajouter']);
        Route::delete('dossiers/{dossier}/elements/{type}/{id}', [\App\Http\Controllers\API\DossierController::class, 'retirer'])->whereNumber('id');
        // Facture unique du dossier : la créer, la défaire (chaque achat retrouve sa facture)
        Route::post('dossiers/{dossier}/facture', [\App\Http\Controllers\API\DossierController::class, 'facturer']);
        Route::delete('dossiers/{dossier}/facture', [\App\Http\Controllers\API\DossierController::class, 'defacturer']);
    });

    // Pièces de visa (stockage privé + download scellé)
    Route::get('clients/{client}/evisa-documents', [EvisaDocumentController::class, 'clientIndex']);
    Route::get('evisa-documents/{document}/download', [EvisaDocumentController::class, 'download']);
    Route::patch('evisa-documents/{document}', [EvisaDocumentController::class, 'update']);
    Route::delete('evisa-documents/{document}', [EvisaDocumentController::class, 'destroy']);

    // Réservations
    Route::get('reservations/export', [ReservationController::class, 'export'])->middleware('journal:liste des réservations');
    Route::get('reservations/fournisseurs', [ReservationController::class, 'fournisseurs']);
    // Import Excel (responsables) : modèle, vérification sans rien écrire, import
    Route::middleware('role:owner,admin,super_admin')->group(function () {
        Route::get('reservations/import/modele', [\App\Http\Controllers\API\ReservationImportController::class, 'modele']);
        Route::post('reservations/import/verifier', [\App\Http\Controllers\API\ReservationImportController::class, 'verifier'])->middleware('throttle:20,1');
        Route::post('reservations/import', [\App\Http\Controllers\API\ReservationImportController::class, 'importer'])->middleware('throttle:10,1');
    });
    // Responsables et comptable
    Route::middleware('role:owner,admin,super_admin,comptable')->group(function () {
        // État des ventes du mois (prix d'achat et frais : réservé aux responsables et au comptable)
        Route::get('rapports/etat-ventes', [\App\Http\Controllers\API\RapportController::class, 'etatVentes']);
        // Chiffre d'affaires mois par mois, et année par année
        Route::get('rapports/chiffre-affaires', [\App\Http\Controllers\API\RapportController::class, 'chiffreAffaires']);
        // Compte de résultat, par mois et par année
        Route::get('rapports/compte-resultat', [ComptabiliteController::class, 'compteResultat']);
        Route::get('rapports/compte-resultat/excel', [ComptabiliteController::class, 'compteResultatExcel']);
        Route::get('rapports/compte-resultat/pdf', [ComptabiliteController::class, 'compteResultatPdf']);
        // Prix d'achat complété après coup : le prix payé par le client ne change pas
        Route::get('rapports/prix-achat', [ComptabiliteController::class, 'ventesSansPrixAchat']);
        Route::patch('reservations/{reservation}/prix-achat', [ComptabiliteController::class, 'prixAchatReservation']);
        Route::patch('demandes-visa/{demande}/prix-achat', [ComptabiliteController::class, 'prixAchatVisa']);
        // Clôture d'un mois ; sa réouverture est réservée aux responsables (contrôlée dans le contrôleur)
        Route::post('clotures', [ComptabiliteController::class, 'cloturer']);
        Route::get('clotures/{mois}', [ComptabiliteController::class, 'avantCloture']);
        Route::post('clotures/{mois}/rouvrir', [ComptabiliteController::class, 'rouvrir']);
    });
    // Modifier un fournisseur (nom, type) sans quitter la vente : tous les membres, comme la page Fournisseurs
    Route::patch('reservations/fournisseurs/{fournisseur}', [ReservationController::class, 'modifierFournisseur']);
    Route::apiResource('reservations', ReservationController::class);
    Route::post('reservations/{reservation}/confirmer', [ReservationController::class, 'confirmer']);
    Route::post('reservations/{reservation}/annuler', [ReservationController::class, 'annuler']);
    Route::post('reservations/{reservation}/encaisser', [ReservationController::class, 'encaisser']);

    // Pénalités sur réservations (Phase 2 Niveau 2)
    Route::get('reservations/{reservation}/penalites',  [ReservationController::class, 'penaliteIndex']);
    Route::post('reservations/{reservation}/penalize',  [ReservationController::class, 'penalize']);
    Route::delete('penalites/{penalite}',               [ReservationController::class, 'penaliteDestroy']);
    Route::get('reservations/{reservation}/devis-pdf', [ReservationController::class, 'devisPdf']);
    Route::get('reservations/{reservation}/bon', [ProductionController::class, 'bonReservation']);

    // Suivi client : lien, documents remis, justificatifs reçus. Formule Pro et plus (module
    // « suivi_client ») ; côté public, ResoudreLienSuivi coupe aussi les liens d'une agence sans ce module.
    Route::middleware('plan:suivi_client')->group(function () {
        Route::prefix('dossiers/{type}/{id}/suivi')->whereIn('type', ['reservation', 'visa', 'dossier'])->whereNumber('id')->group(function () {
            Route::get('/',               [SuiviController::class, 'show']);
            Route::post('lien',           [SuiviController::class, 'lien']);
            Route::post('lien/envoye',    [SuiviController::class, 'envoye']);
            Route::post('lien/email',     [SuiviController::class, 'email'])->middleware('throttle:10,1');
            Route::delete('lien',         [SuiviController::class, 'desactiver']);
            Route::post('documents',      [SuiviController::class, 'documentStore']);
        });
        Route::get('suivi-documents/{document}/download',  [SuiviController::class, 'download']);
        Route::delete('suivi-documents/{document}',        [SuiviController::class, 'documentDestroy']);
        Route::post('suivi-documents/{document}/valider',  [SuiviController::class, 'valider']);
        Route::post('suivi-documents/{document}/refuser',  [SuiviController::class, 'refuser']);
    });

    // Cotations (voyages de groupe) et modèles réutilisables
    Route::get('cotations/prestations', [CotationController::class, 'prestations']);
    Route::get('cotations/programmes', [CotationController::class, 'programmes']);
    Route::apiResource('cotations', CotationController::class);
    Route::post('cotations/{cotation}/photo', [CotationController::class, 'uploadPhoto']);
    // Photos des jours d'un programme (voyages et devis)
    Route::post('programme-photos', [\App\Http\Controllers\API\ProgrammePhotoController::class, 'store'])->middleware('throttle:60,1');
    Route::get('programme-photos/{nom}', [\App\Http\Controllers\API\ProgrammePhotoController::class, 'show']);
    Route::get('cotations/{cotation}/photo', [CotationController::class, 'showPhoto']);
    Route::delete('cotations/{cotation}/photo', [CotationController::class, 'deletePhoto']);
    Route::post('cotations/{cotation}/dupliquer', [CotationController::class, 'dupliquer']);
    Route::post('cotations/{cotation}/lien', [CotationController::class, 'lien']);
    Route::post('cotations/{cotation}/convertir', [CotationController::class, 'convertir']);
    Route::get('cotations/{cotation}/pdf', [CotationController::class, 'pdf']);

    // Factures + PDF
    Route::get('factures', [FactureController::class, 'index']);
    Route::get('factures/export', [FactureController::class, 'export'])->middleware('journal:liste des factures');
    Route::get('factures/non-facturees', [FactureController::class, 'nonFacturees']);
    Route::get('factures/a-trier', [FactureController::class, 'aTrier']);
    Route::post('factures/trier', [FactureController::class, 'trier'])->middleware('role:owner,admin,super_admin,comptable');
    Route::post('factures/trier/defaire', [FactureController::class, 'defaireTri'])->middleware('role:owner,admin,super_admin,comptable');
    Route::post('factures', [FactureController::class, 'storeStandalone']);
    Route::get('factures/{facture}', [FactureController::class, 'show'])->whereNumber('facture');
    Route::patch('factures/{facture}', [FactureController::class, 'update']);
    // Paiement en plusieurs fois : les échéances d'une facture
    Route::put('factures/{facture}/echeances', [FactureController::class, 'echeances']);
    Route::post('reservations/{reservation}/factures', [FactureController::class, 'store']);
    Route::post('factures/{facture}/emettre', [FactureController::class, 'emettre']);
    Route::post('factures/{facture}/annuler', [FactureController::class, 'annulerFacture']);
    Route::get('factures/{facture}/pdf', [FactureController::class, 'pdf']);
    Route::post('factures/{facture}/pdf', [FactureController::class, 'pdfStream']);
    Route::delete('/factures/{facture}', [FactureController::class, 'destroy']);

    // Dépenses — module premium « Fournisseurs & dépenses » (toutes les formules)
    Route::apiResource('depenses', DepenseController::class)
        ->middleware('plan:suppliers_expenses');
    // Fournisseurs : même module, ouverts à tous les membres de l'agence, agents compris (2026-12-18)
    Route::middleware('plan:suppliers_expenses')->group(function () {
        // Avant la ressource : « export » et « import » ne doivent pas être lus comme un id
        Route::get('fournisseurs/export', [FournisseurController::class, 'export'])->middleware('journal:liste des fournisseurs');
        Route::get('fournisseurs/import/modele', [FournisseurController::class, 'modele']);
        Route::post('fournisseurs/import', [FournisseurController::class, 'import'])->middleware('throttle:20,1');
        Route::apiResource('fournisseurs', FournisseurController::class);
    });

    // Avoirs clients (wallet / crédit prépayé)
    Route::get('avoirs/stats', [AvoirController::class, 'stats']);
    Route::get('avoirs', [AvoirController::class, 'index']);
    Route::post('avoirs', [AvoirController::class, 'store']);
    Route::get('avoirs/{avoir}', [AvoirController::class, 'show'])->whereNumber('avoir');
    Route::patch('avoirs/{avoir}', [AvoirController::class, 'update'])->whereNumber('avoir');
    Route::get('avoirs/{avoir}/recu', [AvoirController::class, 'recu'])->whereNumber('avoir');
    Route::post('avoirs/{avoir}/annuler', [AvoirController::class, 'annuler'])->whereNumber('avoir');
    Route::delete('avoirs/{avoir}', [AvoirController::class, 'destroy']);
    Route::get('clients/{client}/avoirs', [AvoirController::class, 'clientHistory']);
    Route::get('clients/{client}/solde-avoir', [AvoirController::class, 'solde']);


    // Paiements
    Route::get('dashboard', [DashboardController::class, 'index']);
    // Ce que chaque membre a vendu et encaissé dans le mois (responsables)
    Route::get('dashboard/equipe', [DashboardController::class, 'equipe'])->middleware('role:owner,admin,super_admin,comptable');
    Route::get('rappels', [RappelController::class, 'index']);
    // Membres de l'agence (nom et photo) pour le filtre « Membre » du journal
    Route::get('equipe', [UserController::class, 'equipe']);
    Route::get('paiements',                        [PaiementController::class, 'index']);
    Route::get('paiements/export',                 [PaiementController::class, 'export'])->middleware('journal:liste des paiements');
    Route::get('paiements/{paiement}/recu',        [PaiementController::class, 'recu'])->whereNumber('paiement');
    Route::post('paiements/{paiement}/annuler',    [PaiementController::class, 'annuler']);
    Route::post('factures/{facture}/paiements',    [PaiementController::class, 'store']);
    Route::put('paiements/{paiement}',             [PaiementController::class, 'update']);
    Route::delete('paiements/{paiement}',          [PaiementController::class, 'destroy']);

    // Agence courante (en LECTURE) — accessible à tous les rôles
    // pour que le frontend puisse afficher le branding (logo, couleur, etc.)
    Route::get('agency/me', [AgencyController::class, 'show']);

    // =========================
    // Admin only (multi-tenancy : owner, admin, ou super_admin)
    // =========================
    Route::middleware('role:owner,admin,super_admin')->group(function () {

        // Agence : modification des settings et upload logo (admin uniquement)
        Route::patch('agency/me',         [AgencyController::class, 'update']);
        Route::post('agency/me/logo',     [AgencyController::class, 'uploadLogo']);
        Route::delete('agency/me/logo',   [AgencyController::class, 'deleteLogo']);
        // Cachet et signature posés sur les PDF (fichier privé, aperçu réservé aux admins)
        Route::post('agency/me/cachet',   [AgencyController::class, 'uploadCachet']);
        Route::get('agency/me/cachet',    [AgencyController::class, 'showCachet']);
        Route::delete('agency/me/cachet', [AgencyController::class, 'deleteCachet']);

        // Users (admin-only CRUD)
        Route::get('users/export',                 [UserController::class, 'export'])->middleware('journal:liste de l’équipe');
        Route::post('users/bulk',                  [UserController::class, 'bulk']);
        Route::apiResource('users', UserController::class);
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword']);
        Route::delete('users/{user}/double-verification', [DoubleVerificationController::class, 'retirerMembre']);
        Route::get('users/{user}/stats',           [UserController::class, 'stats']);

        // Logs d'activité
        Route::get('activity-logs', [ActivityLogController::class, 'index']);
    });

    // Accès du support Hironda : le propriétaire répond (les administrateurs voient et
    // peuvent fermer un accès ouvert ; ils répondent seulement s'il n'y a pas de propriétaire)
    Route::middleware('role:owner,admin')->prefix('agency/acces-support')->group(function () {
        Route::get('/',                 [AccesSupportController::class, 'liste']);
        Route::post('{id}/accorder',    [AccesSupportController::class, 'accorder'])->whereNumber('id');
        Route::post('{id}/refuser',     [AccesSupportController::class, 'refuser'])->whereNumber('id');
        Route::post('{id}/terminer',    [AccesSupportController::class, 'terminer'])->whereNumber('id');
    });

    // =========================
    // SUPER-ADMIN ONLY (pilotage cross-agences de la plateforme)
    // =========================
    Route::middleware('role:super_admin')->prefix('super-admin')->group(function () {
        Route::get('stats',                          [SuperAdminController::class, 'stats']);
        Route::get('revenue',                        [SuperAdminController::class, 'revenue']);
        Route::get('announcements',                  [SuperAdminController::class, 'announcements']);
        Route::post('announcements',                 [SuperAdminController::class, 'announce']);
        Route::get('agencies',                       [SuperAdminController::class, 'listAgencies']);
        Route::get('agencies/export',                [SuperAdminController::class, 'exportAgencies']);
        Route::get('agencies/{id}',                  [SuperAdminController::class, 'showAgency'])->whereNumber('id');
        Route::post('agencies',                      [SuperAdminController::class, 'createAgency']);
        Route::patch('agencies/{agency}',            [SuperAdminController::class, 'updateAgency']);
        Route::patch('agencies/{agency}/suspend',    [SuperAdminController::class, 'toggleSuspension']);
        Route::post('agencies/{agency}/extend',       [SuperAdminController::class, 'extendSubscription']);
        Route::post('agencies/{agency}/reset-owner-password', [SuperAdminController::class, 'resetOwnerPassword']);
        Route::post('agencies/{id}/restore',         [SuperAdminController::class, 'restoreAgency']);
        // Entrer dans une agence : avec l'accord du propriétaire ; et lui écrire par e-mail
        Route::get('agencies/{agency}/acces',        [AccesSupportController::class, 'etat']);
        Route::post('agencies/{agency}/acces',       [AccesSupportController::class, 'demander'])->middleware('throttle:10,1,acces-support');
        Route::delete('agencies/{agency}/acces',     [AccesSupportController::class, 'retirer']);
        Route::post('agencies/{agency}/ecrire',      [AccesSupportController::class, 'ecrire'])->middleware('throttle:10,1,ecrire-proprietaire');
        Route::delete('agencies/{agency}',           [SuperAdminController::class, 'destroyAgency']);
    });

    // =========================
    // BILLING — souscription / renouvellement de l'abonnement plateforme
    // =========================
    // Lancé par le owner/admin de l'agence. Autorisé même si l'essai est
    // expiré (whitelisté dans EnsureSubscriptionActive) pour permettre de payer.
    // role:owner,admin → l'état de l'abonnement et l'historique de paiement sont
    // des données sensibles, réservées aux responsables (pas aux agents).
    Route::prefix('billing')->middleware('role:owner,admin')->group(function () {
        Route::get('summary',  [BillingController::class, 'summary']);
        Route::get('payments', [BillingController::class, 'history']);
        Route::post('checkout', [BillingController::class, 'checkout'])->middleware('throttle:10,1');
        // Demande de devis Entreprise : prévient la plateforme (borné contre l'envoi en boucle)
        Route::post('devis-entreprise', [BillingController::class, 'demandeEntreprise'])->middleware('throttle:3,10');

        // Paiement de TEST (fournisseur factice, hors production uniquement) :
        // l'agence choisit explicitement « réussi » ou « annulé » sur l'écran de
        // test. Le contrôleur répond 404 en production ou avec PayDunya.
        Route::get('test/{reference}',          [BillingController::class, 'paiementTest']);
        Route::post('test/{reference}/payer',   [BillingController::class, 'payerTest']);
        Route::post('test/{reference}/annuler', [BillingController::class, 'annulerTest']);
    });
});

// =========================
// BILLING WEBHOOK (PUBLIC — appelé par le provider de paiement)
// =========================
// Pas d'auth:sanctum : c'est le serveur PayDunya qui appelle. La sécurité
// repose sur la vérification de signature / re-confirmation côté provider.
// Seul « paydunya » est accepté (le fournisseur factice n'a pas de webhook).
// throttle:60,1 : borne l'endpoint public contre le martèlement (un provider
// légitime n'émet que quelques IPN par paiement).
Route::middleware('throttle:60,1')->post('billing/webhook/{provider}', [BillingController::class, 'webhook']);
