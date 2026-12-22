<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Cotation;
use App\Models\CotationLien;
use App\Models\CotationLigne;
use App\Models\Voyage;
use App\Services\CotationDepenseService;
use App\Services\InscriptionService;
use App\Services\PrestationsDepart;
use App\Services\Proposition;
use App\Support\CotationReglages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cotations de voyages (excursions, circuits, Oumrah…). Le calcul du prix est fait
 * par App\Services\CotationCalculator, à partir des réglages propres à l'agence.
 */
class CotationController extends Controller
{
    /** GET /cotations?search=&statut=&per_page= */
    public function index(Request $request)
    {
        $q = Cotation::query()
            ->with(['client:id,nom,prenom,telephone', 'lien:id,cotation_id,derniere_ouverture', Cotation::AVEC_CREATEUR])
            ->withCount('lignes')
            ->creePar($request->integer('cree_par') ?: null);

        if ($request->filled('search')) {
            $s = '%' . trim((string) $request->get('search')) . '%';
            $q->where(function ($w) use ($s) {
                $w->where('titre', 'like', $s)
                  ->orWhere('reference', 'like', $s)
                  ->orWhere('destination', 'like', $s)
                  ->orWhereHas('client', fn ($c) => $c->where('nom', 'like', $s)->orWhere('prenom', 'like', $s));
            });
        }

        // Compteurs des puces : même recherche, tous statuts
        $counts = (clone $q)->toBase()->reorder()->select('statut')->selectRaw('count(*) as n')->groupBy('statut')->pluck('n', 'statut')->map(fn ($n) => (int) $n);

        if (in_array($request->get('statut'), Cotation::STATUTS, true)) {
            $q->where('statut', $request->get('statut'));
        }

        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));
        return response()->json($q->orderByDesc('updated_at')->paginate($perPage)->toArray() + ['counts' => $counts]);
    }

    /** GET /cotations/{cotation} */
    public function show(Cotation $cotation)
    {
        return response()->json($this->present($cotation));
    }

    /** POST /cotations */
    public function store(Request $request)
    {
        $data = $this->validated($request, true);

        $cotation = DB::transaction(function () use ($data) {
            $lignes = $data['lignes'] ?? [];
            unset($data['lignes']);

            // Ce que la demande ne précise pas vient des réglages de l'agence
            $cotation = Cotation::create($data + CotationReglages::parametres(current_agency()) + ['statut' => 'brouillon']);
            $cotation->refresh();
            $this->assignReference($cotation);
            $this->syncLignes($cotation, $lignes);
            $cotation->refreshPrix();
            return $cotation;
        });

        return response()->json($this->present($cotation), Response::HTTP_CREATED);
    }

    /** PUT /cotations/{cotation} */
    public function update(Request $request, Cotation $cotation)
    {
        $data = $this->validated($request, false);

        DB::transaction(function () use ($cotation, $data) {
            $lignes = $data['lignes'] ?? null;
            unset($data['lignes']);

            $cotation->update($data);
            $this->assignReference($cotation);
            if (is_array($lignes)) {
                $this->syncLignes($cotation, $lignes);
            }
            $cotation->unsetRelation('lignes');
            $cotation->refreshPrix();
        });

        return response()->json($this->present($cotation->fresh()));
    }

    /** DELETE /cotations/{cotation} */
    public function destroy(Cotation $cotation)
    {
        $cotation->delete();
        return response()->json(['message' => 'Devis supprimé.']);
    }

    /**
     * POST /cotations/{cotation}/dupliquer
     * Repart d'une cotation existante : autre version pour le même client (dates, voyageurs),
     * ou même voyage pour un autre client. Le prix est recalculé avec ce qui change.
     */
    public function dupliquer(Request $request, Cotation $cotation)
    {
        $data = $request->validate([
            'client_id' => ['sometimes', 'nullable', existsInTenant('clients')],
            'titre'     => ['sometimes', 'string', 'max:200'],
            'date_debut'  => ['sometimes', 'nullable', 'date'],
            'date_fin'    => ['sometimes', 'nullable', 'date', 'after_or_equal:date_debut'],
            'pax_payants' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'enfants'     => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ], [
            'date_fin.after_or_equal' => 'La date de retour ne peut pas précéder la date de départ.',
            'pax_payants.min'         => 'Il faut au moins 1 voyageur.',
        ]);

        $copy = DB::transaction(function () use ($cotation, $data) {
            $copy = $cotation->replicate(['reference', 'reservation_id', 'inscription_id', 'prix_par_pax', 'prix_total', 'envoyee_le', 'formule_choisie', 'photo_path']);
            $copy->statut    = 'brouillon';
            $copy->titre     = $data['titre'] ?? $cotation->titre;
            $copy->client_id = array_key_exists('client_id', $data) ? $data['client_id'] : $cotation->client_id;
            $copy->fill(array_intersect_key($data, array_flip(['date_debut', 'date_fin', 'pax_payants', 'enfants'])));
            $copy->individuelles = min((int) $copy->individuelles, (int) $copy->pax_payants);
            // L'ancienne date de validité n'a plus de sens : celle des réglages de l'agence repart d'aujourd'hui
            $jours = CotationReglages::pour(current_agency())['validite_jours'];
            $copy->valide_jusqu_au = $jours ? today()->addDays($jours) : null;
            // Même client : une autre version du même devis. Autre client : un devis à part.
            $copy->origine_id = $copy->client_id && $copy->client_id === $cotation->client_id ? ($cotation->origine_id ?? $cotation->id) : null;
            $copy->save();
            $this->assignReference($copy);
            // La copie a sa propre photo : retirer l'une ne retire pas l'autre
            if ($source = $cotation->photo_path) {
                $disque = Storage::disk('local');
                if ($disque->exists($source)) {
                    $chemin = $this->cheminPhoto($copy);
                    $disque->copy($source, $chemin);
                    $copy->forceFill(['photo_path' => $chemin])->saveQuietly();
                }
            }

            // Voyage plus long ou plus court : les coûts comptés sur toutes les nuits (ou tous les jours) suivent
            $nuits = fn (Cotation $c) => $c->date_debut && $c->date_fin && $c->date_fin->gte($c->date_debut) ? (int) $c->date_debut->diffInDays($c->date_fin) : null;
            [$avant, $apres] = [$nuits($cotation), $nuits($copy)];
            foreach ($cotation->lignes as $l) {
                $ligne = $l->only([
                    'position', 'categorie', 'prestation', 'fournisseur', 'unite', 'quantite', 'cout_unitaire', 'devise',
                    'type', 'capacite', 'cout_enfant', 'cout_individuelle', 'formule', 'statut', 'note',
                ]);
                $plus = ['nuit' => 0, 'jour' => 1][$l->unite] ?? null;
                if ($plus !== null && $avant !== null && $apres !== null && $avant !== $apres && (float) $l->quantite === (float) ($avant + $plus) && $apres + $plus > 0) {
                    $ligne['quantite'] = $apres + $plus;
                }
                $copy->lignes()->create($ligne);
            }
            $copy->refreshPrix();
            return $copy;
        });

        return response()->json($this->present($copy), Response::HTTP_CREATED);
    }

    /**
     * POST /cotations/{cotation}/convertir
     * Le client accepte : voyage sur mesure, départ privé et inscription (place, prix figé,
     * facture), plus les dépenses prévues. La cotation devient « acceptée ».
     */
    public function convertir(Request $request, Cotation $cotation)
    {
        $deja = fn (?Cotation $c) => $c && ($c->inscription_id || $c->reservation_id);
        if ($deja($cotation)) {
            return response()->json(['message' => 'Ce devis a déjà été accepté.'], 422);
        }
        if (! $cotation->client_id) {
            return response()->json([
                'message' => 'Choisissez un client avant de créer son inscription.',
                'errors'  => ['client_id' => ["Client requis pour créer l'inscription."]],
            ], 422);
        }
        if (! $cotation->date_debut) {
            return response()->json([
                'message' => "Indiquez la date de départ du voyage avant de créer l'inscription.",
                'errors'  => ['date_debut' => ['Indiquez la date de départ du voyage.']],
            ], 422);
        }

        // Plusieurs formules : le client en a choisi une
        $formules = $cotation->formulesActives();
        $formule = null;
        if ($formules) {
            $cles = array_column($formules, 'cle');
            $formule = $request->input('formule');
            if (! in_array($formule, $cles, true)) {
                return response()->json([
                    'message' => 'Indiquez la formule choisie par le client.',
                    'errors'  => ['formule' => ['Indiquez la formule choisie par le client.']],
                ], 422);
            }
        }

        $depenses = 0;
        $inscription = DB::transaction(function () use ($cotation, $deja, $formule, &$depenses) {
            // Deux clics simultanés ne créent pas deux inscriptions
            $verrou = Cotation::whereKey($cotation->id)->lockForUpdate()->first();
            abort_if($deja($verrou), 422, 'Ce devis a déjà été accepté.');
            if ($formule) {
                $cotation->forceFill(['formule_choisie' => $formule])->save();
            }
            $cotation->loadMissing('lignes');
            $calcul = $cotation->calcul();

            $nom = $cotation->titre . ($calcul['nom'] ? " ({$calcul['nom']})" : '');
            $voyage = Voyage::create([
                'categorie' => 'Sur mesure', 'nom' => mb_substr($nom, 0, 150), 'destination' => $cotation->destination ? mb_substr($cotation->destination, 0, 150) : null,
                'duree' => count((array) $cotation->programme) ? mb_substr(count($cotation->programme) . ' jours', 0, 50) : null,
                'programme' => $cotation->programme ?: null,
                'passeport_requis' => $cotation->lignes->contains('categorie', 'Visa'),
                'inclus' => $cotation->inclus, 'conditions' => $cotation->conditions, 'actif' => false, 'sur_mesure' => true,
            ]);
            $depart = $voyage->departs()->create([
                'date_depart' => $cotation->date_debut, 'date_retour' => $cotation->date_fin, 'prive' => true, 'places' => null,
            ]);
            // Un tarif par sorte de voyageur, gratuités à 0 : le total est celui de la cotation
            $lignes = [];
            $ajouter = function (string $libelle, float $prix, int $quantite) use ($voyage, &$lignes) {
                if ($quantite > 0) {
                    $lignes[] = ['tarif_id' => $voyage->tarifs()->create(compact('libelle', 'prix') + ['personnes' => 1, 'actif' => true])->id, 'quantite' => $quantite];
                }
            };
            $ajouter($calcul['enfants'] || $calcul['individuelles'] ? 'Adulte' : 'Voyageur', $calcul['prix_par_pax'], $calcul['pax_payants'] - $calcul['individuelles']);
            $ajouter('Adulte en chambre individuelle', $calcul['prix_individuelle'], $calcul['individuelles']);
            $ajouter('Enfant', $calcul['prix_enfant'], $calcul['enfants']);
            $ajouter('Gratuité', 0, $calcul['gratuites']);

            $inscription = InscriptionService::creer([
                'depart_id' => $depart->id, 'client_id' => $cotation->client_id, 'lignes' => $lignes, 'cle' => "cotation-{$cotation->id}",
                'notes' => "Inscription issue du devis {$cotation->reference}.",
            ], (int) $cotation->agency_id, auth()->id());
            $parLigne = [];
            $depenses = CotationDepenseService::creer($cotation, $depart, $inscription, $parLigne);
            // Ce qui a été chiffré est maintenant à réserver
            PrestationsDepart::depuisCotation($cotation, $depart, $parLigne);
            $cotation->update(['inscription_id' => $inscription->id, 'statut' => 'acceptee']);
            $cotation->refreshPrix();

            return $inscription;
        });

        return response()->json([
            'message'     => 'Inscription créée à partir du devis.',
            'inscription' => $inscription->only(['id', 'reference', 'montant_total']),
            'depenses'    => $depenses,
            'cotation'    => $this->present($cotation->fresh()),
        ], Response::HTTP_CREATED);
    }

    /** GET /cotations/{cotation}/pdf — proposition client : service et prix total, rien de la cotation */
    public function pdf(Cotation $cotation)
    {
        $cotation->loadMissing(['lignes', 'client']);
        $agency = Agency::find($cotation->agency_id);

        $pdf = Pdf::loadView('pdf.cotation', [
            'cotation'  => $cotation,
            'calcul'    => $cotation->calcul(),
            'agency'    => $agency,
            'logoPath'  => $agency?->logoFilePath(),
            'photoPath' => $cotation->photoFilePath(),
        ])->setPaper('a4');

        $name = $cotation->reference ?: $cotation->id;
        return $pdf->stream("proposition-{$name}.pdf", ['Attachment' => false]);
    }

    /**
     * POST /cotations/{cotation}/lien : le lien de la page du client (créé au besoin).
     * `nouveau` : un autre lien, l'ancien ne s'ouvre plus.
     */
    public function lien(Request $request, Cotation $cotation)
    {
        return response()->json(CotationLien::pour($cotation, $request->boolean('nouveau'))->setRelation('cotation', $cotation)->presenter(), Response::HTTP_CREATED);
    }

    /**
     * GET /cotations/programmes?q=
     * Programmes déjà écrits (voyages et cotations), pour reprendre un jour ou tout le déroulé.
     * Chaque mot cherché peut être dans le nom, la destination ou les jours, accents ignorés.
     */
    public function programmes(Request $request)
    {
        $plat = fn (string $s) => mb_strtolower(Str::ascii($s));
        $mots = preg_split('/\s+/', $plat(trim((string) $request->get('q'))), -1, PREG_SPLIT_NO_EMPTY);
        $saufCotation = $request->integer('sauf_cotation');
        $saufVoyage = $request->integer('sauf_voyage');

        $voyages = Voyage::query()->where('sur_mesure', false)->whereNotNull('programme')->whereKeyNot($saufVoyage)->orderByDesc('updated_at')->limit(200)
            ->get(['id', 'nom', 'destination', 'programme', 'inclus', 'updated_at'])
            ->map(fn (Voyage $v) => ['source' => 'voyage', 'id' => $v->id, 'titre' => $v->nom] + $v->only(['destination', 'programme', 'inclus', 'updated_at']));
        $cotations = Cotation::query()->whereNotNull('programme')->whereKeyNot($saufCotation)->orderByDesc('updated_at')->limit(200)
            ->get(['id', 'titre', 'destination', 'programme', 'inclus', 'updated_at'])
            ->map(fn (Cotation $c) => ['source' => 'cotation', 'id' => $c->id, 'titre' => $c->titre] + $c->only(['destination', 'programme', 'inclus', 'updated_at']));

        // Deux versions d'un même devis ont souvent le même déroulé : une seule suffit
        $liste = $voyages->concat($cotations)->filter(fn ($p) => count((array) $p['programme']) > 0)
            ->filter(function ($p) use ($mots, $plat) {
                $texte = $plat($p['titre'] . ' ' . $p['destination'] . ' ' . collect((array) $p['programme'])->map(fn ($j) => ($j['titre'] ?? '') . ' ' . ($j['texte'] ?? ''))->implode(' '));

                return collect($mots)->every(fn ($m) => str_contains($texte, $m));
            })
            ->sortByDesc('updated_at')->unique(fn ($p) => md5(json_encode($p['programme'])))->take(15)->values()
            ->map(fn ($p) => ['jours' => array_values(array_map(fn ($j) => ['titre' => (string) ($j['titre'] ?? ''), 'texte' => (string) ($j['texte'] ?? ''),
                'photos' => array_values(array_filter((array) ($j['photos'] ?? []), 'is_string'))], (array) $p['programme']))]
                + array_diff_key($p, ['programme' => 1, 'updated_at' => 1]));

        return response()->json(['data' => $liste]);
    }

    /**
     * GET /cotations/prestations?q=
     * Prestations déjà chiffrées par l'agence, la plus récente d'abord : un clic remplit la ligne.
     */
    public function prestations(Request $request)
    {
        $q = trim((string) $request->get('q'));
        $lignes = CotationLigne::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($o) => $o->where('prestation', 'like', '%' . $q . '%')->orWhere('fournisseur', 'like', '%' . $q . '%')))
            ->orderByDesc('id')->limit(300)
            ->get(['prestation', 'fournisseur', 'categorie', 'cout_unitaire', 'devise', 'type', 'capacite', 'unite', 'cout_enfant', 'cout_individuelle']);

        // Une suggestion par prestation et fournisseur : le dernier prix connu
        $vues = [];
        $out = [];
        foreach ($lignes as $l) {
            $cle = mb_strtolower(trim($l->prestation)) . '|' . mb_strtolower(trim((string) $l->fournisseur));
            if (isset($vues[$cle])) {
                continue;
            }
            $vues[$cle] = true;
            $out[] = $l->toArray();
            if (count($out) >= 12) {
                break;
            }
        }

        return response()->json(['data' => $out]);
    }

    /** POST /cotations/{cotation}/photo — photo ou affiche en tête de la proposition (8 Mo au plus). */
    public function uploadPhoto(Request $request, Cotation $cotation)
    {
        $request->validate([
            'photo' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:8192',
        ], [
            'photo.required'  => 'Choisissez une photo.',
            'photo.mimes'     => 'Formats acceptés : PNG, JPG ou WebP.',
            'photo.mimetypes' => 'Formats acceptés : PNG, JPG ou WebP.',
            'photo.max'       => 'La photo ne doit pas dépasser 8 Mo.',
        ]);

        $jpeg = $this->photoReduite($request->file('photo')->getRealPath());
        if ($jpeg === null) {
            throw ValidationException::withMessages(['photo' => 'Cette image ne peut pas être lue.']);
        }

        $disque = Storage::disk('local');
        $ancien = $cotation->photo_path;
        $chemin = $this->cheminPhoto($cotation);
        $disque->put($chemin, $jpeg);
        $cotation->forceFill(['photo_path' => $chemin])->saveQuietly();
        if ($ancien && $ancien !== $chemin) {
            $disque->delete($ancien);
        }

        return response()->json(['message' => 'Photo enregistrée.', 'a_photo' => true]);
    }

    /** GET /cotations/{cotation}/photo */
    public function showPhoto(Cotation $cotation)
    {
        $chemin = $cotation->photoFilePath();
        if (! $chemin) {
            return response()->json(['message' => 'Aucune photo.'], 404);
        }

        return response()->file($chemin, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    /** DELETE /cotations/{cotation}/photo */
    public function deletePhoto(Cotation $cotation)
    {
        if ($cotation->photo_path) {
            Storage::disk('local')->delete($cotation->photo_path);
            $cotation->forceFill(['photo_path' => null])->saveQuietly();
        }

        return response()->json(['message' => 'Photo retirée.', 'a_photo' => false]);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function cheminPhoto(Cotation $cotation): string
    {
        return sprintf('cotation-photos/agency-%d-cotation-%d-%s.jpg', $cotation->agency_id, $cotation->id, Str::random(16));
    }

    /** JPEG de 1600 px de large au plus : le PDF reste léger. */
    private function photoReduite(string $source): ?string
    {
        $donnees = @file_get_contents($source);
        $img = $donnees !== false ? @imagecreatefromstring($donnees) : false;
        if (! $img) {
            return null;
        }
        $l = imagesx($img);
        if ($l > 1600) {
            $img = imagescale($img, 1600) ?: $img;
        }
        ob_start();
        imagejpeg($img, null, 82);
        imagedestroy($img);

        return (string) ob_get_clean();
    }


    /** Formules (deux ou plus, sinon aucune) et programme (jours non vides), tels qu'enregistrés. */
    private function normaliser(array $data): array
    {
        if (array_key_exists('formules', $data)) {
            $f = array_values(array_map(fn ($x) => [
                'cle' => (string) $x['cle'], 'nom' => trim((string) ($x['nom'] ?? '')),
                'prix_impose' => isset($x['prix_impose']) && $x['prix_impose'] !== '' ? (float) $x['prix_impose'] : null,
            ], (array) ($data['formules'] ?? [])));
            $data['formules'] = count($f) >= 2 ? $f : null;
        }
        if (array_key_exists('programme', $data)) {
            $agence = (int) \App\Support\Tenant::id();
            $jours = array_values(array_filter(array_map(fn ($j) => array_filter([
                'titre' => trim((string) ($j['titre'] ?? '')), 'texte' => trim((string) ($j['texte'] ?? '')),
                'photos' => \App\Support\PhotosProgramme::propres($agence, $j['photos'] ?? []),
            ], fn ($v, $k) => $k !== 'photos' || $v, ARRAY_FILTER_USE_BOTH), (array) ($data['programme'] ?? [])),
                fn ($j) => $j['titre'] !== '' || $j['texte'] !== '' || ! empty($j['photos'])));
            $data['programme'] = $jours ?: null;
        }

        return $data;
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        $data = $request->validate([
            'titre'           => [$req, 'string', 'max:200'],
            'client_id'       => ['sometimes', 'nullable', existsInTenant('clients')],
            'destination'     => ['sometimes', 'nullable', 'string', 'max:150'],
            'date_debut'      => ['sometimes', 'nullable', 'date'],
            'date_fin'        => ['sometimes', 'nullable', 'date', 'after_or_equal:date_debut'],
            'pax_payants'     => [$req, 'integer', 'min:1', 'max:1000'],
            'gratuites'       => ['sometimes', 'integer', 'min:0', 'max:200'],
            'enfants'         => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'individuelles'   => ['sometimes', 'integer', 'min:0', 'max:1000', function ($attr, $v, $fail) use ($request) {
                if ($request->filled('pax_payants') && (int) $v > (int) $request->input('pax_payants')) {
                    $fail("Pas plus de chambres individuelles que d'adultes.");
                }
            }],
            'formules'               => ['sometimes', 'nullable', 'array', 'max:4'],
            'formules.*.cle'         => ['required', 'string', 'max:8', 'distinct'],
            'formules.*.nom'         => ['nullable', 'string', 'max:80'],
            'formules.*.prix_impose' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'programme'         => ['sometimes', 'nullable', 'array', 'max:60'],
            'programme.*.titre' => ['nullable', 'string', 'max:150'],
            'programme.*.texte' => ['nullable', 'string', 'max:3000'],
            'programme.*.photos'   => ['nullable', 'array', 'max:' . \App\Support\PhotosProgramme::MAX],
            'programme.*.photos.*' => ['string', \App\Support\PhotosProgramme::regle()],
            'gain_mode'       => ['sometimes', Rule::in(CotationReglages::MODES)],
            'gain_montant'    => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            'prix_impose'     => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'taux_eur'        => ['sometimes', 'numeric', 'min:0'],
            'marge_pct'       => ['sometimes', 'numeric', 'min:0', 'max:500'],
            'commission_pct'  => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'frais_dossier'   => ['sometimes', 'numeric', 'min:0'],
            'imprevus'        => ['sometimes', 'numeric', 'min:0'],
            'arrondi'         => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'valide_jusqu_au' => ['sometimes', 'nullable', 'date'],
            'statut'          => ['sometimes', Rule::in(Cotation::STATUTS)],
            'inclus'          => ['sometimes', 'nullable', 'string', 'max:5000'],
            'conditions'      => ['sometimes', 'nullable', 'string', 'max:5000'],
            'notes'           => ['sometimes', 'nullable', 'string', 'max:5000'],

            'lignes'                  => ['sometimes', 'array', 'max:200'],
            'lignes.*.categorie'      => ['nullable', 'string', 'max:60'],
            'lignes.*.prestation'     => ['required', 'string', 'max:255'],
            'lignes.*.fournisseur'    => ['nullable', 'string', 'max:150'],
            'lignes.*.unite'          => ['nullable', Rule::in(CotationLigne::UNITES)],
            'lignes.*.quantite'       => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'lignes.*.cout_unitaire'  => ['required', 'numeric', 'min:0', 'max:999999999'],
            'lignes.*.devise'         => ['nullable', Rule::in(CotationLigne::DEVISES)],
            'lignes.*.type'           => ['required', Rule::in(CotationLigne::TYPES)],
            'lignes.*.capacite'       => ['nullable', 'integer', 'min:1', 'max:500'],
            'lignes.*.cout_enfant'    => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lignes.*.cout_individuelle' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lignes.*.formule'        => ['nullable', 'string', 'max:8'],
            'lignes.*.statut'         => ['nullable', Rule::in(CotationLigne::STATUTS)],
            'lignes.*.note'           => ['nullable', 'string', 'max:255'],
        ], [
            'titre.required'                 => 'Indiquez le nom du voyage.',
            'pax_payants.required'           => 'Indiquez le nombre de voyageurs.',
            'pax_payants.min'                => 'Il faut au moins 1 voyageur.',
            'date_fin.after_or_equal'        => 'La date de retour ne peut pas précéder la date de départ.',
            'lignes.*.prestation.required'   => 'Chaque ligne doit avoir une prestation.',
            'lignes.*.cout_unitaire.required' => 'Chaque ligne doit avoir un coût.',
            'formules.*.cle.distinct'        => 'Deux formules ne peuvent pas avoir la même clé.',
        ]);

        return $this->normaliser($data);
    }

    /** Remplace toutes les lignes par celles envoyées (ordre conservé). */
    private function syncLignes(Cotation $cotation, array $lignes): void
    {
        $cotation->lignes()->delete();
        foreach (array_values($lignes) as $i => $l) {
            $cotation->lignes()->create([
                'position'      => $i,
                'categorie'     => ($l['categorie'] ?? null) ?: null,
                'prestation'    => $l['prestation'],
                'fournisseur'   => $l['fournisseur'] ?? null,
                'unite'         => $l['unite'] ?? null,
                'quantite'      => $l['quantite'] ?? 1,
                'cout_unitaire' => $l['cout_unitaire'],
                'devise'        => $l['devise'] ?? 'XOF',
                'type'          => $l['type'],
                'capacite'      => in_array($l['type'], ['chambre', 'vehicule'], true) ? ($l['capacite'] ?? null) : null,
                'cout_enfant'   => in_array($l['type'], ['variable', 'chambre'], true) ? ($l['cout_enfant'] ?? null) : null,
                'cout_individuelle' => in_array($l['type'], ['variable', 'chambre'], true) ? ($l['cout_individuelle'] ?? null) : null,
                'formule'       => ($l['formule'] ?? null) ?: null,
                'statut'        => $l['statut'] ?? 'a_confirmer',
                'note'          => $l['note'] ?? null,
            ]);
        }
    }

    /** Référence « {PRÉFIXE}-COT-{AAMMJJ}-{NNN} ». */
    private function assignReference(Cotation $cotation): void
    {
        if ($cotation->reference) {
            return;
        }
        $agencyPrefix = Agency::find($cotation->agency_id)?->ref_prefix ?? 'UT';
        $prefix = "{$agencyPrefix}-COT-" . now()->format('ymd') . '-';

        $last = Cotation::withTrashed()->where('reference', 'like', $prefix . '%')->orderByDesc('reference')->value('reference');
        $next = ($last && preg_match('/-(\d{3,})$/', $last, $m)) ? (int) $m[1] + 1 : 1;

        $cotation->forceFill(['reference' => $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT)])->saveQuietly();
    }

    private function present(Cotation $cotation): array
    {
        $cotation->loadMissing(['client:id,nom,prenom,telephone,email', 'lignes', 'reservation:id,reference', 'inscription:id,reference', Cotation::AVEC_CREATEUR]);
        $cotation->loadMissing(['lien', 'reponses']);
        $origine = $cotation->origine_id ?? $cotation->id;
        $versions = Cotation::query()->whereKeyNot($cotation->id)->where(fn ($w) => $w->where('origine_id', $origine)->orWhere('id', $origine))
            ->orderBy('id')->get(['id', 'reference', 'titre', 'statut', 'date_debut', 'date_fin', 'pax_payants', 'enfants', 'prix_total']);

        return [
            'lien'     => $cotation->lien?->setRelation('cotation', $cotation->withoutRelations())->presenter(),
            'versions' => $versions->map(fn (Cotation $v) => $v->only(['id', 'reference', 'titre', 'statut', 'pax_payants', 'enfants', 'prix_total'])
                + ['date_debut' => $v->date_debut?->toDateString(), 'date_fin' => $v->date_fin?->toDateString()])->all(),
            'etat_client' => Proposition::etat($cotation),
        ] + $cotation->toArray() + ['calcul' => $cotation->calcul()];
    }
}
