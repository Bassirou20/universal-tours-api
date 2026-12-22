<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Cotation;
use App\Models\CotationLien;
use App\Models\CotationReponse;
use App\Services\NotificationService;
use App\Services\Proposition;
use App\Services\SuiviClient;
use App\Services\TachesAuto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Page d'une proposition, ouverte par le client (sans compte). Le middleware
 * `lien.proposition` a déjà vérifié le lien et fixé l'agence.
 */
class PropositionPubliqueController extends Controller
{
    /** Questions gardées par proposition (anti-abus). */
    private const MAX_QUESTIONS = 20;

    public function show(Request $request)
    {
        $lien = $this->lien($request);

        // Aperçu depuis l'application de l'agence : ne compte pas comme une ouverture
        if (! $request->boolean('apercu')) {
            $premiere = $lien->premiere_ouverture === null;
            $lien->forceFill([
                'premiere_ouverture' => $lien->premiere_ouverture ?? now(), 'derniere_ouverture' => now(), 'ouvertures' => $lien->ouvertures + 1,
            ])->save();
            if ($premiere) {
                ActivityLog::record('proposition_ouverte', "Proposition {$lien->cotation->reference} ouverte par le client", $lien->cotation);
            }
        }

        return response()->json(Proposition::page($lien));
    }

    public function photo(Request $request)
    {
        $chemin = $this->lien($request)->cotation->photoFilePath();
        abort_unless((bool) $chemin, 404);

        return response()->file($chemin, ['Content-Type' => 'image/jpeg']);
    }

    /** Photo d'un jour : seulement une de celles que cite le programme de cette proposition. */
    public function photoDuJour(Request $request, string $token, string $nom)
    {
        $c = $this->lien($request)->cotation;
        abort_unless(in_array($nom, \App\Support\PhotosProgramme::duProgramme($c->programme), true), 404);
        $f = \App\Support\PhotosProgramme::fichier((int) $c->agency_id, $nom, $request->boolean('vignette'));
        abort_unless((bool) $f, 404);

        return response()->file($f, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function pdf(Request $request)
    {
        return app(CotationController::class)->pdf($this->lien($request)->cotation);
    }

    /** Le client accepte : la cotation passe « Acceptée », l'agence crée ensuite l'inscription. */
    public function accepter(Request $request)
    {
        $lien = $this->lien($request);
        $this->exigerReponsePossible($lien);
        $data = $request->validate([
            'nom' => ['required', 'string', 'min:2', 'max:150'],
            'formule' => ['nullable', 'string', 'max:8'],
            'montant' => ['required', 'numeric'],
            'accord' => ['accepted'],
        ], [
            'nom.*' => 'Indiquez votre nom et votre prénom.',
            'accord.accepted' => 'Cochez la case pour donner votre accord.',
        ]);

        $reponse = DB::transaction(function () use ($lien, $data) {
            $c = Cotation::whereKey($lien->cotation_id)->lockForUpdate()->firstOrFail();
            $etat = Proposition::etat($c);
            abort_if($etat === 'acceptee', 422, 'Cette proposition a déjà été acceptée.');
            abort_unless($etat === 'ouverte', 422, "Ce prix n'est plus garanti. Contactez votre agence.");

            $prix = Proposition::prix($c->loadMissing('lignes')->calcul());
            $choix = count($prix) > 1 ? collect($prix)->firstWhere('cle', $data['formule'] ?? null) : $prix[0];
            abort_unless((bool) $choix, 422, 'Choisissez une formule.');
            // L'agence a changé le prix pendant que le client lisait : il doit le revoir d'abord
            abort_if(abs($choix['total'] - (float) $data['montant']) > 0.5, 409, 'Le prix vient de changer. Relisez la proposition avant de donner votre accord.');

            $reponse = CotationReponse::create([
                'agency_id' => $lien->agency_id, 'cotation_id' => $c->id, 'type' => CotationReponse::ACCORD, 'nom' => trim($data['nom']),
                'formule' => $choix['cle'], 'formule_nom' => $choix['nom'], 'montant' => $choix['total'],
            ]);
            $c->update(['statut' => 'acceptee'] + ($choix['cle'] ? ['formule_choisie' => $choix['cle']] : []));
            $c->refreshPrix();

            return $reponse;
        });

        $c = $lien->cotation->refresh();
        $somme = number_format((float) $reponse->montant, 0, ',', ' ') . ' XOF' . ($reponse->formule_nom ? ", formule {$reponse->formule_nom}" : '');
        ActivityLog::record('proposition_acceptee', "Proposition {$c->reference} acceptée en ligne par {$reponse->nom} ({$somme})", $c);
        NotificationService::notifyAll(
            type: 'proposition_acceptee', title: "Proposition acceptée : {$reponse->nom}",
            body: "{$reponse->nom} accepte « {$c->titre} » pour {$somme}. Il reste à créer son inscription depuis le devis {$c->reference}.",
            url: "/cotations/{$c->id}", data: ['cotation_id' => $c->id], agencyId: $lien->agency_id,
        );

        return response()->json(Proposition::page($lien), 201);
    }

    /** Une question : l'agence est prévenue et répond par téléphone, WhatsApp ou e-mail. */
    public function question(Request $request)
    {
        $lien = $this->lien($request);
        $this->exigerReponsePossible($lien);
        $data = $request->validate([
            'nom' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:3', 'max:2000'],
        ], ['message.*' => 'Écrivez votre question (2 000 caractères au plus).']);

        $c = $lien->cotation;
        abort_if($c->reponses()->where('type', CotationReponse::QUESTION)->count() >= self::MAX_QUESTIONS, 422, 'Vous avez déjà envoyé plusieurs questions. Contactez directement votre agence.');

        $q = CotationReponse::create([
            'agency_id' => $lien->agency_id, 'cotation_id' => $c->id, 'type' => CotationReponse::QUESTION,
            'nom' => trim((string) ($data['nom'] ?? '')) ?: (SuiviClient::nom($c->client) ?: 'Le client'), 'message' => trim($data['message']),
        ]);
        TachesAuto::question($c, $q);
        ActivityLog::record('proposition_question', "Question du client sur la proposition {$c->reference}", $c);
        NotificationService::notifyAll(
            type: 'proposition_question', title: "Question de {$q->nom}",
            body: NotificationService::phrases('« ' . mb_strimwidth($q->message, 0, 160, '…') . ' »', "Sur la proposition {$c->reference}, « {$c->titre} »", 'Répondez par téléphone, WhatsApp ou e-mail'),
            url: "/cotations/{$c->id}", data: ['cotation_id' => $c->id], agencyId: $lien->agency_id,
        );

        return response()->json(Proposition::page($lien), 201);
    }

    private function lien(Request $request): CotationLien
    {
        return $request->attributes->get('lien');
    }

    private function exigerReponsePossible(CotationLien $lien): void
    {
        abort_if($lien->cotation->statut === 'brouillon', 422, 'Votre agence met à jour cette proposition.');
        abort_unless(SuiviClient::depotOuvert($lien->agency_id), 422, 'La réponse en ligne est momentanément indisponible. Contactez votre agence.');
    }
}
