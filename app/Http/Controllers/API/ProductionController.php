<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\DepartPrestation;
use App\Models\Dossier;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\VoyageDepart;
use App\Services\Carnet;
use App\Services\PrestationsDepart;
use App\Services\VoyageursDepart;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\NomDocument;

/**
 * Production d'un départ : prestations à réserver, bons d'échange, carnets de voyage et liste
 * des participants. Tous les membres de l'agence y travaillent, comme sur les départs.
 */
class ProductionController extends Controller
{
    /** POST /departs/{depart}/prestations */
    public function store(Request $request, VoyageDepart $depart)
    {
        return response()->json($this->present(PrestationsDepart::creer($depart, $this->valider($request, true))), 201);
    }

    /** PUT /prestations/{prestation} */
    public function update(Request $request, DepartPrestation $prestation)
    {
        return response()->json($this->present(PrestationsDepart::modifier($prestation, $this->valider($request, false))));
    }

    /** DELETE /prestations/{prestation} */
    public function destroy(DepartPrestation $prestation)
    {
        PrestationsDepart::supprimer($prestation);

        return response()->json(['message' => 'Prestation retirée.']);
    }

    /** POST /departs/{depart}/prestations/statut : même statut pour plusieurs prestations. */
    public function statuer(Request $request, VoyageDepart $depart)
    {
        $data = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ] + $this->reglesStatut('required'), $this->messages());

        return response()->json(['modifiees' => PrestationsDepart::statuer($depart, $data['ids'], array_diff_key($data, ['ids' => 1]))]);
    }

    /** POST /departs/{depart}/prestations/reprendre : {source: couts|precedent} */
    public function reprendre(Request $request, VoyageDepart $depart)
    {
        $data = $request->validate(['source' => ['required', 'in:couts,precedent']]);

        return response()->json(['ajoutees' => PrestationsDepart::reprendre($depart, $data['source'])], 201);
    }

    /** POST /prestations/{prestation}/bon : donne son numéro au bon et garde le nom à y mettre. */
    public function emettreBon(Request $request, DepartPrestation $prestation)
    {
        $data = $request->validate(['destinataire' => ['nullable', 'string', 'max:150']]);

        return response()->json($this->present(PrestationsDepart::emettreBon($prestation, $data['destinataire'] ?? null)));
    }

    /** GET /prestations/{prestation}/bon (PDF) */
    public function bon(DepartPrestation $prestation)
    {
        abort_unless((bool) $prestation->bon_numero, 404, "Ce bon d'échange n'a pas encore été émis.");

        return $this->pdf('bon', ['b' => Carnet::bonPrestation($prestation)], (int) $prestation->agency_id, NomDocument::bonPrestation($prestation));
    }

    /** GET /reservations/{reservation}/bon (PDF) : hôtel ou voiture confirmés */
    public function bonReservation(Reservation $reservation)
    {
        $b = Carnet::bonReservation($reservation);

        return $this->pdf('bon', ['b' => $b], (int) $reservation->agency_id, NomDocument::bonReservation($reservation, (string) $b['numero']));
    }

    /** GET /inscriptions/{inscription}/carnet (PDF) */
    public function carnet(Inscription $inscription)
    {
        return $this->pdf('carnet', ['k' => Carnet::pourInscription($inscription)], (int) $inscription->agency_id, NomDocument::carnet($inscription));
    }

    /** GET /dossiers/{dossier}/carnet (PDF) */
    public function carnetDossier(Dossier $dossier)
    {
        return $this->pdf('carnet', ['k' => Carnet::pourDossier($dossier)], (int) $dossier->agency_id, NomDocument::carnetDossier($dossier));
    }

    /** GET /departs/{depart}/participants (PDF pour le prestataire, sans prix ni paiement) */
    public function participants(VoyageDepart $depart)
    {
        $depart->load('voyage');

        return $this->pdf('participants', ['depart' => $depart] + VoyageursDepart::participants($depart), (int) $depart->agency_id,
            NomDocument::depart('Participants', $depart), 'landscape');
    }

    // ────────────────────────────────────────────────────────────────────────

    /** @param string $nom nom du fichier ({@see NomDocument}) */
    private function pdf(string $vue, array $donnees, int $agencyId, string $nom, string $sens = 'portrait')
    {
        $agency = Agency::find($agencyId);

        // Seuls les caractères utilisés sont mis dans le fichier : dix fois plus léger à envoyer
        return Pdf::setOption(['isFontSubsettingEnabled' => true])
            ->loadView("pdf.{$vue}", $donnees + ['agency' => $agency, 'logoPath' => $agency?->logoFilePath()])
            ->setPaper('a4', $sens)->stream($nom);
    }

    private function present(DepartPrestation $p): array
    {
        return PrestationsDepart::presenter($p->fresh(['depense', 'inscription.client']), PrestationsDepart::avecDepenses((int) $p->agency_id));
    }

    private function valider(Request $request, bool $creation): array
    {
        $req = $creation ? 'required' : 'sometimes';

        return $request->validate([
            'categorie'       => [$req, Rule::in(DepartPrestation::CATEGORIES)],
            'libelle'         => [$req, 'string', 'max:190'],
            'detail'          => ['sometimes', 'nullable', 'string', 'max:190'],
            'inscription_id'  => ['sometimes', 'nullable', 'integer'],
            'date_debut'      => ['sometimes', 'nullable', 'date'],
            'date_fin'        => ['sometimes', 'nullable', 'date'],
            'heure'           => ['sometimes', 'nullable', 'date_format:H:i'],
            'lieu'            => ['sometimes', 'nullable', 'string', 'max:190'],
            'fournisseur_id'  => ['sometimes', 'nullable', existsInTenant('fournisseurs')],
            'fournisseur_nom' => ['sometimes', 'nullable', 'string', 'max:150'],
            'remarques'       => ['sometimes', 'nullable', 'string', 'max:2000'],
            'cout'            => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
        ] + $this->reglesStatut('sometimes'), $this->messages());
    }

    private function reglesStatut(string $req): array
    {
        return [
            'statut'              => [$req, Rule::in(DepartPrestation::STATUTS)],
            'option_jusqu_au'     => ['nullable', 'date', 'required_if:statut,' . DepartPrestation::OPTION],
            'numero_confirmation' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    private function messages(): array
    {
        return [
            'libelle.required'            => 'Indiquez la prestation.',
            'categorie.required'          => 'Choisissez une catégorie.',
            'option_jusqu_au.required_if' => "Indiquez jusqu'à quand l'option est gardée.",
            'heure.date_format'           => "L'heure s'écrit comme 14:30.",
            'fournisseur_id.exists'       => "Ce fournisseur n'existe pas dans votre agence.",
        ];
    }
}
