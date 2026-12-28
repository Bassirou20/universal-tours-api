<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\TacheMail;
use App\Models\Cotation;
use App\Models\Tache;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\Createur;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tâches de l'équipe : ce qu'il faut faire, pour quand et par qui. Ouvertes à tous les
 * membres, agents compris (relancer un client, préparer un devis, confirmer une option).
 */
class TacheController extends Controller
{
    private const LIMITE = 300;

    public const PERSONNES_MAX = 20;

    /**
     * GET /taches?vue=a_faire|faites&qui=moi|equipe|{id}&search=&sujet_type=&sujet_id=&limite=
     * « moi » : mes tâches et celles de toute l'équipe (sans personne désignée).
     */
    public function index(Request $request)
    {
        if (! current_agency()) { // super-admin hors d'une agence
            return response()->json(['data' => [], 'compteurs' => $this->compteurs(collect()), 'faites' => 0]);
        }
        $base = $this->filtrer($request);

        if ($request->get('vue') === 'faites') {
            $p = (clone $base)->whereNotNull('fait_le')->orderByDesc('fait_le')->orderByDesc('id')->paginate(min(100, max(1, (int) $request->get('per_page', 30))));

            return response()->json(['data' => $this->presenter(collect($p->items())), 'page' => $p->currentPage(), 'derniere_page' => $p->lastPage(), 'total' => $p->total()]);
        }

        $dates = (clone $base)->aFaire()->toBase()->pluck('echeance');
        $taches = (clone $base)->aFaire()->orderByRaw('echeance is null')->orderBy('echeance')->orderByRaw('heure is null')->orderBy('heure')->orderBy('id')
            ->limit(min(self::LIMITE, max(1, (int) $request->get('limite', self::LIMITE))))->get();

        return response()->json([
            'data' => $this->presenter($taches), 'compteurs' => $this->compteurs($dates),
            'faites' => $request->has('limite') ? 0 : (clone $base)->whereNotNull('fait_le')->count(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->valider($request, true);
        $t = new Tache($data);
        $this->rappelHeure($t);
        $t->save();
        $this->confier($t, $this->personnes($request));
        $this->prevenir($t, $t->assignes()->pluck('users.id')->all());

        return response()->json($this->presenter(collect([$t]))[0], Response::HTTP_CREATED);
    }

    public function update(Request $request, Tache $tache)
    {
        $avant = $tache->assignes()->pluck('users.id')->all();
        $tache->fill($this->valider($request, false, $tache));
        if ($tache->isDirty(['echeance', 'heure'])) {
            $this->rappelHeure($tache);
        }
        $tache->save();
        $this->confier($tache, $this->personnes($request));
        $this->prevenir($tache, array_values(array_diff($tache->assignes()->pluck('users.id')->all(), $avant)));

        return response()->json($this->presenter(collect([$tache]))[0]);
    }

    /** POST /taches/{tache}/faite { faite: bool } : cocher ou décocher. */
    public function faite(Request $request, Tache $tache)
    {
        $faite = $request->validate(['faite' => ['required', 'boolean']])['faite'];
        $tache->forceFill($faite
            ? ['fait_le' => $tache->fait_le ?? now(), 'fait_par' => $tache->fait_par ?? $request->user()?->id]
            : ['fait_le' => null, 'fait_par' => null])->save();

        return response()->json($this->presenter(collect([$tache]))[0]);
    }

    public function destroy(Tache $tache)
    {
        $tache->delete();

        return response()->json(['message' => 'Tâche supprimée.']);
    }

    // ────────────────────────────────────────────────────────────────────────

    private function filtrer(Request $request)
    {
        $qui = (string) $request->get('qui', 'equipe');

        return Tache::query()
            ->when($qui === 'moi', fn ($q) => $q->de((int) $request->user()->id))
            ->when(ctype_digit($qui), fn ($q) => $q->whereHas('assignes', fn ($m) => $m->whereKey((int) $qui)))
            ->when($request->filled('sujet_type') && $request->filled('sujet_id'), fn ($q) => $q->where('sujet_type', $request->get('sujet_type'))->where('sujet_id', (int) $request->get('sujet_id')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', (int) $request->get('client_id')))
            ->when(trim((string) $request->get('search')) !== '', function ($q) use ($request) {
                $like = '%' . trim((string) $request->get('search')) . '%';
                $q->where(fn ($w) => $w->where('titre', 'like', $like)->orWhere('note', 'like', $like)
                    ->orWhereHas('client', fn ($c) => $c->where('nom', 'like', $like)->orWhere('prenom', 'like', $like)));
            });
    }

    /** En retard, aujourd'hui, dans les 7 jours, plus tard, sans date. */
    private function compteurs(Collection $dates): array
    {
        $jour = today()->toDateString();
        $semaine = today()->addDays(7)->toDateString();
        $c = ['retard' => 0, 'aujourdhui' => 0, 'semaine' => 0, 'plus_tard' => 0, 'sans_date' => 0];
        foreach ($dates as $d) {
            $d = $d === null ? null : substr((string) $d, 0, 10);
            $c[match (true) {
                $d === null => 'sans_date', $d < $jour => 'retard', $d === $jour => 'aujourdhui', $d <= $semaine => 'semaine', default => 'plus_tard',
            }]++;
        }

        return $c + ['total' => $dates->count()];
    }

    private function valider(Request $request, bool $creation, ?Tache $tache = null): array
    {
        $data = $request->validate([
            'titre'      => [$creation ? 'required' : 'sometimes', 'string', 'max:190'],
            'note'       => ['sometimes', 'nullable', 'string', 'max:2000'],
            'echeance'   => ['sometimes', 'nullable', 'date'],
            'heure'      => ['sometimes', 'nullable', 'date_format:H:i'],
            // Une ou plusieurs personnes ; liste vide : toute l'équipe (assigne_a : une seule, ancien écran)
            'assignes'   => ['sometimes', 'array', 'max:' . self::PERSONNES_MAX],
            'assignes.*' => ['integer', 'distinct', existsInTenant('users')],
            'assigne_a'  => ['sometimes', 'nullable', 'integer', existsInTenant('users')],
            'client_id'  => ['sometimes', 'nullable', 'integer', existsInTenant('clients')],
            'sujet_type' => ['sometimes', 'nullable', Rule::in(array_keys(Tache::SUJETS))],
            'sujet_id'   => ['nullable', 'integer', 'required_with:sujet_type'],
        ], [
            'titre.required' => 'Écrivez ce qu\'il faut faire.',
            'titre.max'      => 'Le titre ne doit pas dépasser 190 caractères : mettez les détails dans la note.',
            'assigne_a.*'    => 'Choisissez un membre de votre agence.',
            'assignes.max'   => 'Choisissez au plus ' . self::PERSONNES_MAX . " personnes, ou confiez la tâche à toute l'équipe.",
            'assignes.*.*'   => 'Choisissez des membres de votre agence.',
            'heure.*'        => "Écrivez l'heure ainsi : 14:30.",
        ]);
        if (isset($data['titre'])) {
            $data['titre'] = trim($data['titre']);
        }
        if (isset($data['assignes'])) {
            $data['assigne_a'] = $data['assignes'][0] ?? null;
            unset($data['assignes']);
        }
        // Une heure sans jour n'a pas de sens ; sans jour, l'heure s'efface
        $jour = array_key_exists('echeance', $data) ? $data['echeance'] : $tache?->echeance;
        if (! empty($data['heure']) && ! $jour) {
            throw ValidationException::withMessages(['heure' => "Choisissez d'abord le jour de la tâche."]);
        }
        if (array_key_exists('echeance', $data) && ! $data['echeance']) {
            $data['heure'] = null;
        }
        if (! empty($data['sujet_type'])) {
            $sujet = (Tache::SUJETS[$data['sujet_type']][0])::find($data['sujet_id']);
            if (! $sujet) {
                throw ValidationException::withMessages(['sujet_id' => 'Cette fiche est introuvable.']);
            }
            // La tâche d'une fiche est aussi celle de son client
            if (empty($data['client_id']) && empty($tache?->client_id) && $sujet->getAttribute('client_id')) {
                $data['client_id'] = $sujet->getAttribute('client_id');
            }
        }

        return $data;
    }

    /**
     * Le rappel de l'heure repart quand le jour ou l'heure change ; une heure déjà passée
     * au moment où on l'écrit n'en mérite pas (voir RappelerTachesHeure).
     */
    private function rappelHeure(Tache $t): void
    {
        $moment = $t->moment();
        $t->rappel_heure_le = $moment !== null && $moment->lte(now()) ? now() : null;
    }

    /** Les personnes choisies à l'écran, ou null quand la demande n'en parle pas. */
    private function personnes(Request $request): ?array
    {
        return $request->has('assignes') ? array_map('intval', (array) $request->input('assignes')) : null;
    }

    private function confier(Tache $t, ?array $ids): void
    {
        if ($ids !== null) {
            $t->assignes()->sync($ids);
        }
        $t->unsetRelation('assignes');
    }

    /**
     * Chaque personne à qui la tâche vient d'être confiée par quelqu'un d'autre est prévenue,
     * dans l'appli et par e-mail.
     *
     * @param  array<int, int>  $ids
     */
    private function prevenir(Tache $t, array $ids): void
    {
        $auteur = auth()->user();
        $membres = User::query()->where('agency_id', $t->agency_id)->where('actif', true)->whereKey($ids)->whereKeyNot($auteur?->id ?? 0)->get();
        if ($membres->isEmpty()) {
            return;
        }
        $texte = NotificationService::phrases(
            $t->echeance ? 'À faire pour le ' . $t->echeance->format('d/m/Y') . ($t->heure ? ' à ' . Tache::heureFr($t->heureCourte()) : '') : 'Sans date limite',
            $auteur ? 'Confiée par ' . NotificationService::nom($auteur) : null,
        );
        foreach ($membres as $membre) {
            NotificationService::notifyUser($membre->id, 'tache_assignee', "Une tâche pour vous : {$t->titre}", $texte, '/taches', ['tache_id' => $t->id]);
        }

        // Les e-mails après la réponse : la personne n'a pas toujours l'application ouverte
        $nomAuteur = $auteur ? NotificationService::nom($auteur) : null;
        defer(function () use ($t, $membres, $nomAuteur) {
            $tache = $t->fresh() ?? $t;
            foreach ($membres as $membre) {
                TacheMail::envoyer($membre, TacheMail::CONFIEE, [$tache], $nomAuteur);
            }
        });
    }

    /** Tâches telles qu'affichées, avec ce qu'elles concernent (une requête par sorte de fiche). */
    private function presenter(Collection $taches): array
    {
        $taches = \Illuminate\Database\Eloquent\Collection::make($taches->all());
        $taches->load(['client' => fn ($q) => $q->withTrashed()->select('id', 'nom', 'prenom', 'telephone', 'email'),
            'assignes:id,prenom,nom,photo_path,actif', 'auteurFait:id,prenom,nom,photo_path', Tache::AVEC_CREATEUR,
            'fichiers:id,tache_id,original_name,size,mime_type']);

        $fiches = [];
        foreach ($taches->whereNotNull('sujet_type')->groupBy('sujet_type') as $type => $groupe) {
            if (! isset(Tache::SUJETS[$type])) {
                continue;
            }
            $fiches[$type] = (Tache::SUJETS[$type][0])::query()->whereKey($groupe->pluck('sujet_id')->unique()->all())
                ->when($type === 'depart', fn ($q) => $q->with('voyage:id,nom,deleted_at'))->when($type === 'cotation', fn ($q) => $q->with('lien'))->get()->keyBy('id');
        }
        $membre = fn (?User $u) => $u ? ['id' => $u->id, 'prenom' => $u->prenom, 'nom' => $u->nom, 'photo_url' => $u->photo_url] : null;

        return $taches->map(function (Tache $t) use ($fiches, $membre) {
            $fiche = $t->sujet_type ? ($fiches[$t->sujet_type][$t->sujet_id] ?? null) : null;

            return [
                'id' => $t->id, 'titre' => $t->titre, 'note' => $t->note, 'echeance' => $t->echeance?->toDateString(), 'heure' => $t->heureCourte(),
                'fait_le' => $t->fait_le?->toIso8601String(), 'fait_par' => $membre($t->auteurFait),
                'assignes' => $t->assignes->map($membre)->values()->all(),
                'assigne' => $membre($t->assignes->first()), // la première : écran d'avant, pas encore rechargé
                'auto_type' => $t->auto_type, 'createur' => Createur::de($t),
                'client' => $t->client ? $t->client->only(['id', 'prenom', 'nom', 'telephone', 'email']) : null,
                'fichiers' => $t->fichiers->map->presenter()->values()->all(),
                'sujet' => $fiche ? ['type' => $t->sujet_type, 'id' => $fiche->id, 'url' => Tache::SUJETS[$t->sujet_type][1] . $fiche->id, 'libelle' => $this->libelle($t->sujet_type, $fiche)] : null,
                // De quoi écrire la relance sans ouvrir la cotation
                'cotation' => $fiche instanceof Cotation ? [
                    'reference' => $fiche->reference, 'titre' => $fiche->titre, 'envoyee_le' => $fiche->envoyee_le?->toDateString(),
                    'expiration' => $fiche->valide_jusqu_au?->toDateString(), 'lien' => $fiche->lien?->url(),
                ] : null,
            ];
        })->values()->all();
    }

    private function libelle(string $type, $f): string
    {
        return match ($type) {
            'depart'   => ($f->voyage?->nom ?? 'Départ') . ($f->date_depart ? ', départ du ' . $f->date_depart->format('d/m/Y') : ''),
            'cotation' => "Devis {$f->reference}", 'inscription' => "Inscription {$f->reference}", 'reservation' => "Réservation {$f->reference}",
            'visa'     => "Visa {$f->reference}", 'dossier' => "Dossier {$f->reference}",
        };
    }
}
