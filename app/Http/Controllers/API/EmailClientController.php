<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\MessageClientMail;
use App\Models\Agency;
use App\Models\Client;
use App\Support\ExpediteurAgence;
use App\Support\PiecesClient;
use App\Support\SuiviPar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /clients/{client}/email : la fenêtre « Envoyer un message » en version e-mail.
 * Le message part au nom du membre qui suit le dossier et de l'agence : les réponses
 * arrivent aux deux. Ses documents sont joints en PDF.
 */
class EmailClientController extends Controller
{
    /**
     * GET /clients/{client}/signataire?type=&id= : au nom de qui partira l'e-mail, pour que
     * l'écran le dise avant l'envoi. Sans dossier, c'est la personne connectée.
     */
    public function signataire(Request $request, Client $client)
    {
        $d = $request->validate($this->reglesDossier(''));
        $agence = Agency::findOrFail($client->agency_id);
        $membre = ExpediteurAgence::signataire($agence, $request->user(), $d['type'] ?? null, isset($d['id']) ? (int) $d['id'] : null);

        return response()->json(['membre' => $membre ? [
            'id' => $membre->id, 'prenom' => $membre->prenom, 'nom' => $membre->nom,
            // Sans adresse confirmée, les réponses n'arrivent qu'à l'agence
            'recoit' => ExpediteurAgence::adresseDe($membre) !== null,
        ] : null]);
    }

    private function reglesDossier(string $prefixe): array
    {
        return [
            $prefixe . 'type' => ['nullable', 'in:' . implode(',', SuiviPar::types())],
            $prefixe . 'id' => ['nullable', 'integer', 'required_with:' . $prefixe . 'type'],
        ];
    }

    public function envoyer(Request $request, Client $client)
    {
        $data = $request->validate([
            'email' => ['nullable', \App\Support\Saisie::EMAIL, 'max:150'],
            'enregistrer' => ['sometimes', 'boolean'],
            'sujet' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:8000'],
            'pieces' => ['sometimes', 'array', 'max:3'],
            'pieces.*.type' => ['required', 'in:' . implode(',', PiecesClient::TYPES)],
            'pieces.*.id' => ['required', 'integer'],
            'dossier' => ['sometimes', 'nullable', 'array'],
        ] + $this->reglesDossier('dossier.'), [
            'email.email' => "L'adresse e-mail n'est pas valide.",
            'sujet.required' => "Indiquez l'objet de l'e-mail.",
            'message.required' => 'Le message est vide.',
        ]);

        $email = trim((string) ($data['email'] ?? '')) ?: $client->email;
        if (! $email) {
            return response()->json(['message' => "Ce client n'a pas d'adresse e-mail. Saisissez-la pour envoyer le message."], 422);
        }

        // L'adresse gardée sur la fiche ne peut pas être celle d'un autre client : dit avant l'envoi
        $garder = ! empty($data['email']) && ($data['enregistrer'] ?? false) && $client->email !== $email;
        if ($garder && ($autre = Client::where('email', $email)->whereKeyNot($client->id)->first())) {
            $texte = "Cette adresse est déjà celle d'un autre client, " . trim("{$autre->prenom} {$autre->nom}") . ". Décochez l'enregistrement sur la fiche pour envoyer quand même, ou corrigez l'adresse.";

            return response()->json(['message' => $texte, 'errors' => ['email' => [$texte]]], 422);
        }

        $agence = Agency::findOrFail($client->agency_id);
        $pieces = array_map(fn (array $p) => PiecesClient::pdf($p['type'], (int) $p['id']), $data['pieces'] ?? []);

        $membre = ExpediteurAgence::signataire($agence, $request->user(), $data['dossier']['type'] ?? null, isset($data['dossier']['id']) ? (int) $data['dossier']['id'] : null);

        \App\Support\QuotaEmails::prendre($agence);

        try {
            Mail::to($email, trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) ?: null)
                ->send(new MessageClientMail($agence, $data['sujet'], $data['message'], $pieces, $membre));
        } catch (\Throwable $e) {
            Log::warning('E-mail au client non parti', ['client_id' => $client->id, 'erreur' => $e->getMessage()]);

            return response()->json(['message' => "L'e-mail n'a pas pu partir. Réessayez dans quelques minutes."], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if ($garder) {
            $client->update(['email' => $email]);
        }

        Log::info('E-mail envoyé au client', [
            'client_id' => $client->id, 'user_id' => $request->user()?->id, 'signe_par' => $membre?->id, 'pieces' => array_column($data['pieces'] ?? [], 'type'),
        ]);

        return response()->json(['message' => "E-mail envoyé à {$email}.", 'email' => $email]);
    }
}
