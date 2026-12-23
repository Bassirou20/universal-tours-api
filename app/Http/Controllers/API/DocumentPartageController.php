<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\PiecesClient;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use App\Support\NomDocument;

/**
 * Les documents qui accompagnent un message WhatsApp.
 *
 * POST /documents/liens : pour chaque document, son lien public (mis dans le message) et, sur
 * demande, le PDF lui-même (le téléphone le joint au message par sa fenêtre de partage).
 * GET /d/{jeton} : le client ouvre le PDF depuis le lien, sans compte.
 */
class DocumentPartageController extends Controller
{
    public function liens(Request $request)
    {
        $data = $request->validate([
            'pieces' => ['required', 'array', 'min:1', 'max:3'],
            'pieces.*.type' => ['required', 'in:' . implode(',', PiecesClient::TYPES)],
            'pieces.*.id' => ['required', 'integer'],
            'fichiers' => ['sometimes', 'boolean'],
        ], ['pieces.required' => 'Choisissez le document à envoyer.']);

        $fichiers = (bool) ($data['fichiers'] ?? false);
        $liens = array_map(function (array $p) use ($fichiers) {
            $type = $p['type'];
            $id = (int) $p['id'];
            $pdf = $fichiers ? PiecesClient::pdf($type, $id) : null;
            if (! $pdf) {
                PiecesClient::verifier($type, $id);
            }

            return ['type' => $type, 'id' => $id, 'url' => PiecesClient::lien($type, $id), 'jours' => PiecesClient::JOURS]
                + ($pdf ? ['nom' => $pdf['nom'], 'pdf' => base64_encode($pdf['contenu'])] : []);
        }, $data['pieces']);

        Log::info('Documents partagés sur WhatsApp', ['user_id' => $request->user()?->id, 'pieces' => array_map(fn ($p) => $p['type'] . ':' . $p['id'], $data['pieces'])]);

        return response()->json(['liens' => $liens]);
    }

    public function ouvrir(string $jeton)
    {
        $doc = PiecesClient::lire($jeton);
        if (! $doc || ! $doc['agency_id']) {
            return self::page("Ce lien n'est pas valable", "Le document n'a pas été trouvé. Vérifiez que le lien est complet, ou demandez à l'agence de vous le renvoyer.", 404);
        }
        if ($doc['expire']) {
            return self::page('Ce lien a expiré', 'Pour votre sécurité, un lien de document ne reste ouvert que ' . PiecesClient::JOURS . " jours. Demandez à l'agence de vous le renvoyer.", 410);
        }

        Tenant::set($doc['agency_id'], false);
        try {
            $pdf = PiecesClient::pdf($doc['type'], $doc['id']);
        } catch (HttpExceptionInterface $e) {
            return self::page("Ce document n'est plus disponible", "L'agence l'a annulé ou retiré. Contactez-la si vous avez une question.", 410);
        } finally {
            Tenant::reset();
        }

        return response($pdf['contenu'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => NomDocument::disposition($pdf['nom']),
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** Page simple lue par le client de l'agence (il ne connaît pas Hironda). */
    private static function page(string $titre, string $texte, int $code)
    {
        // Texte entre deux balises : les apostrophes restent lisibles
        $t = htmlspecialchars($titre, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        $x = htmlspecialchars($texte, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        $html = <<<HTML
            <!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex"><title>{$t}</title></head>
            <body style="margin:0;font-family:Figtree,Arial,sans-serif;background:#f5f7fb;color:#052468">
            <div style="max-width:440px;margin:15vh auto;padding:28px;background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(5,36,104,.08)">
            <h1 style="font-size:19px;margin:0 0 10px">{$t}</h1><p style="font-size:15px;line-height:1.5;margin:0;color:#334">{$x}</p></div></body></html>
            HTML;

        return response($html, $code, ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
