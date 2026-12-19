<?php

namespace App\Imports;

use App\Models\Fournisseur;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Import Excel des fournisseurs dans l'agence courante (première feuille). Un fournisseur
 * déjà connu par son nom n'est pas doublé : sa fiche est complétée, rien n'est écrasé.
 */
class FournisseursImport implements ToCollection, WithHeadingRow, WithMultipleSheets
{
    public int $ajoutes = 0;
    public int $completes = 0;
    public int $inchanges = 0;
    /** @var array<int, array{ligne: int, message: string}> Lignes non importées. */
    public array $erreurs = [];
    /** @var array<int, array{ligne: int, message: string}> Lignes importées, mais à revoir. */
    public array $remarques = [];

    /** Mots qui disent le type, dans les mots des agences (« Assureur », « Compagnie aérienne »…). */
    private const MOTS = [
        'visas' => 'visa', 'assurances' => 'assur', 'hotels' => 'hotel|hebergement|residence|auberge',
        'voitures' => 'voiture|location|loueur|vehicule|chauffeur', 'impots' => 'impot|taxe|fiscal',
        'billets' => 'billet|avion|aerien|compagnie|vol|consolidateur', 'autre' => 'autre|divers',
    ];

    public function sheets(): array
    {
        return [0 => $this];
    }

    public function collection(Collection $rows)
    {
        abort_if(! tenant_id(), 422, "Choisissez une agence avant d'importer des fournisseurs.");
        if ($rows->isEmpty()) {
            self::refuser('Le fichier ne contient aucun fournisseur.');
        }
        if (! collect(['nom', 'fournisseur', 'raison_sociale', 'nom_du_fournisseur'])->contains(fn ($c) => $rows->first()->has($c))) {
            self::refuser('La colonne « Nom » est introuvable : la première ligne doit contenir les titres des colonnes.');
        }

        $connus = Fournisseur::query()->orderBy('id')->get();
        $parNom = $connus->reverse()->keyBy(fn (Fournisseur $f) => self::cle($f->nom));
        $parEmail = $connus->whereNotNull('email')->keyBy(fn (Fournisseur $f) => mb_strtolower(trim($f->email)));

        foreach ($rows as $i => $row) {
            $ligne = $i + 2; // la première ligne porte les titres
            $v = fn (string ...$cles) => ltrim(Fournisseur::nomPropre((string) collect($cles)->map(fn ($c) => $row[$c] ?? null)->first(fn ($x) => filled($x))), "'");
            $d = [
                'nom'         => $v('nom', 'fournisseur', 'raison_sociale', 'nom_du_fournisseur'),
                'telephone'   => $v('telephone', 'tel', 'mobile', 'portable', 'whatsapp'),
                'email'       => mb_strtolower($v('email', 'e_mail', 'mail')),
                'site_web'    => $v('site_web', 'site', 'site_internet'),
                'description' => $v('note', 'notes', 'description', 'remarque'),
            ];
            $typeEcrit = $v('type', 'type_de_fournisseur', 'categorie');
            $d = array_map(fn ($x) => $x === '' ? null : $x, $d);
            if (! array_filter($d) && $typeEcrit === '') {
                continue; // ligne vide
            }

            $val = Validator::make($d, [
                'nom' => 'required|string|max:255', 'telephone' => ['nullable', 'string', 'max:30', \App\Support\Saisie::TELEPHONE], 'email' => ['nullable', \App\Support\Saisie::EMAIL, 'max:255'],
                'site_web' => 'nullable|string|max:255', 'description' => 'nullable|string|max:5000',
            ], [
                'nom.required' => 'Nom manquant.', 'nom.max' => 'Nom trop long.', 'email.email' => "L'email « {$d['email']} » n'est pas valide.",
                'telephone.max' => 'Téléphone trop long.', 'site_web.max' => 'Site web trop long.', 'description.max' => 'Note trop longue.',
            ]);
            if ($val->fails()) {
                $this->erreurs[] = ['ligne' => $ligne, 'message' => implode(' ', $val->errors()->all())];
                continue;
            }

            $existant = $parNom->get(self::cle($d['nom']));
            $autre = $d['email'] ? $parEmail->get($d['email']) : null;
            if ($autre && $autre->id !== $existant?->id) {
                $this->erreurs[] = ['ligne' => $ligne, 'message' => "{$d['nom']} : cet email est déjà celui de {$autre->nom}."];
                continue;
            }
            $d['type'] = self::type($typeEcrit);
            if ($typeEcrit !== '' && ! $d['type'] && ! $existant?->type) {
                $this->remarques[] = ['ligne' => $ligne, 'message' => "{$d['nom']} : type « {$typeEcrit} » non reconnu, à préciser."];
            }

            if ($existant) {
                $neuf = array_filter($d, fn ($x, $k) => filled($x) && blank($existant->{$k}), ARRAY_FILTER_USE_BOTH);
                $neuf ? $existant->update($neuf) : null;
                $neuf ? $this->completes++ : $this->inchanges++;
            } else {
                $existant = Fournisseur::create($d);
                $this->ajoutes++;
                $parNom->put(self::cle($d['nom']), $existant);
            }
            if ($d['email'] && $existant->email === $d['email']) {
                $parEmail->put($d['email'], $existant);
            }
        }
    }

    /** Le type écrit dans le fichier : son nom dans l'application, ou un mot proche. */
    public static function type(string $ecrit): ?string
    {
        $t = Str::lower(Str::ascii($ecrit));
        if ($t === '') {
            return null;
        }
        foreach (Fournisseur::TYPES as $cle => $nom) {
            if ($t === $cle || $t === Str::lower(Str::ascii($nom))) {
                return $cle;
            }
        }
        foreach (self::MOTS as $cle => $mots) {
            if (preg_match("/\\b({$mots})/", $t)) {
                return $cle;
            }
        }

        return null;
    }

    private static function cle(?string $nom): string
    {
        return mb_strtolower(Fournisseur::nomPropre($nom));
    }

    private static function refuser(string $message): never
    {
        throw ValidationException::withMessages(['fichier' => $message]);
    }
}
