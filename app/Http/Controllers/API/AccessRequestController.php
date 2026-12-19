<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AccessRequest;
use App\Services\NotificationService;
use App\Support\Saisie;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AccessRequestController extends Controller
{
    /**
     * POST /api/access-requests
     * Endpoint PUBLIC : enregistre une demande d'accès depuis la landing page.
     */
    public function store(Request $request)
    {
        // Rate-limit basique par IP : max 3 demandes / 10 min pour éviter le spam
        $ip = $request->ip();
        $key = 'access-request:' . $ip;
        $count = (int) Cache::get($key, 0);
        if ($count >= 3) {
            return response()->json([
                'message' => 'Trop de demandes envoyées récemment. Réessayez dans quelques minutes.',
            ], 429);
        }

        $data = $request->validate([
            'nom'       => ['required', 'string', 'max:120', 'regex:/\pL/u'],
            'prenom'    => ['nullable', 'string', 'max:120'],
            'email'     => ['required', Saisie::EMAIL, 'max:180'],
            'telephone' => ['nullable', 'string', 'max:30', Saisie::TELEPHONE],
            'societe'   => ['nullable', 'string', 'max:180'],
            'message'   => ['nullable', 'string', 'max:2000'],
        ], ['nom.*' => 'Indiquez votre nom.']);

        // Une seule demande d'accès par adresse
        $email = strtolower(trim($data['email']));
        if (AccessRequest::where('type', AccessRequest::TYPE_ACCES)->where('email', $email)->exists()) {
            return $this->dejaRecue();
        }

        // Enregistrement
        try {
            $req = AccessRequest::create([
                'type'       => AccessRequest::TYPE_ACCES,
                'nom'        => trim($data['nom']),
                'prenom'     => isset($data['prenom']) ? trim($data['prenom']) : null,
                'email'      => $email,
                'telephone'  => $data['telephone'] ?? null,
                'societe'    => $data['societe'] ?? null,
                'message'    => $data['message'] ?? null,
                'statut'     => AccessRequest::STATUT_PENDING,
                'ip_address' => $ip,
                'user_agent' => substr((string) $request->userAgent(), 0, 500),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->dejaRecue(); // deux envois au même instant
        }

        // Incrémente le compteur de rate-limit
        Cache::put($key, $count + 1, now()->addMinutes(10));

        $fullName = trim(($req->prenom ?? '') . ' ' . $req->nom) ?: $req->email;
        $bodyParts = ["Email : {$req->email}"];
        if ($req->telephone) $bodyParts[] = "Tél : {$req->telephone}";
        if ($req->societe)   $bodyParts[] = "Société : {$req->societe}";

        // Demande d'un prospect (formulaire public, hors agence) : pour l'équipe plateforme
        NotificationService::notifySuperAdmins(
            type:  'access_request',
            title: "Nouvelle demande d'accès, {$fullName}",
            body:  implode(', ', $bodyParts),
            url:   null,
            data:  ['access_request_id' => $req->id, 'email' => $req->email],
        );

        return response()->json([
            'message' => 'Votre demande a bien été envoyée. Notre équipe vous recontactera rapidement.',
            'id'      => $req->id,
        ], 201);
    }

    private function dejaRecue(): JsonResponse
    {
        $texte = 'Une demande a déjà été envoyée avec cette adresse. Pour la compléter, écrivez-nous sur WhatsApp.';

        return response()->json(['code' => 'email_deja_utilise', 'message' => $texte, 'errors' => ['email' => [$texte]]], 422);
    }
}
