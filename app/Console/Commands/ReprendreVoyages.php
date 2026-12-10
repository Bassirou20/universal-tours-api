<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Forfait;
use App\Models\Produit;
use App\Models\Voyage;
use App\Support\Tenant;
use App\Support\VoyageReglages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reprend les anciens services « Événement » et leurs forfaits dans Voyages. Rien n'est
 * modifié ni effacé dans les anciennes tables. Relançable : un événement déjà repris, ou
 * un voyage du même nom, n'est pas doublé.
 */
class ReprendreVoyages extends Command
{
    protected $signature = 'voyages:reprendre {agence : id de l\'agence}
        {--rattacher=* : forfait:evenement, pour un forfait mal rattaché}
        {--ignorer=* : id de forfait à ne pas reprendre}
        {--simuler : montre sans rien écrire}';

    protected $description = 'Reprend les anciens événements et forfaits dans Voyages';

    public function handle(): int
    {
        $agence = Agency::findOrFail((int) $this->argument('agence'));
        Tenant::set($agence->id, false);
        $simuler = (bool) $this->option('simuler');
        $rattacher = collect($this->option('rattacher'))->mapWithKeys(fn ($r) => [(int) explode(':', $r)[0] => (int) explode(':', $r)[1]]);
        $ignorer = array_map('intval', (array) $this->option('ignorer'));
        $forfaits = Forfait::orderBy('id')->get()->reject(fn ($f) => in_array($f->id, $ignorer, true))
            ->groupBy(fn ($f) => $rattacher[$f->id] ?? (int) $f->event_id);
        $cats = VoyageReglages::pour($agence)['categories'];

        DB::transaction(function () use ($forfaits, $cats, $simuler) {
            foreach (Produit::where('type', 'evenement')->orderBy('id')->get() as $e) {
                if (Voyage::withTrashed()->where('legacy_produit_id', $e->id)->exists()) {
                    $this->line("deja repris : {$e->nom}");
                    continue;
                }
                if ($meme = Voyage::where('sur_mesure', false)->whereRaw('lower(nom) = ?', [mb_strtolower(trim($e->nom))])->first()) {
                    $this->line("existe deja : {$e->nom} (voyage {$meme->id}, laisse tel quel)");
                    continue;
                }
                $tarifs = $this->tarifs($e, $forfaits->get($e->id, collect()));
                $this->line(($simuler ? 'serait repris : ' : 'repris : ') . "{$e->nom} [" . $this->categorie($e->nom, $cats) . ']' . ($e->actif ? '' : ' (hors vente)'));
                foreach ($tarifs as $t) {
                    $this->line("    {$t['libelle']} : {$t['prix']} XOF, {$t['personnes']} place(s)" . ($t['actif'] ? '' : ' (retire)'));
                }
                if (! $simuler) {
                    $v = Voyage::create(['categorie' => $this->categorie($e->nom, $cats), 'nom' => trim($e->nom), 'description' => $e->description, 'actif' => $e->actif]);
                    $v->forceFill(['legacy_produit_id' => $e->id])->saveQuietly();
                    foreach (array_values($tarifs) as $i => $t) {
                        $legacy = $t['legacy'];
                        unset($t['legacy']);
                        $v->tarifs()->create($t + ['position' => $i])->forceFill(['legacy_forfait_id' => $legacy])->saveQuietly();
                    }
                }
            }
        });
        Tenant::reset();

        return self::SUCCESS;
    }

    /** Prix de l'événement, puis ceux des forfaits ; un prix adulte identique n'est pas répété. */
    private function tarifs(Produit $e, $forfaits): array
    {
        $base = (float) $e->prix_base;
        $l = fn (string $libelle, float $prix, int $places, bool $actif, ?int $id) => ['libelle' => $libelle, 'prix' => $prix, 'personnes' => $places, 'actif' => $actif, 'legacy' => $id];
        $out = [$l($forfaits->contains('type', 'famille') ? 'Adulte' : 'Par personne', $base, 1, true, null)];
        foreach ($forfaits as $f) {
            $actif = (bool) $f->actif;
            match ($f->type) {
                'solo'   => $out[] = $l('Solo', (float) $f->prix, 1, $actif, $f->id),
                'couple' => $out[] = $l('Couple', (float) $f->prix, 2, $actif, $f->id),
                default  => array_push($out, ...array_filter([
                    (float) $f->prix_adulte !== $base ? $l('Adulte (famille)', (float) $f->prix_adulte, 1, $actif, $f->id) : null,
                    $l('Enfant', (float) $f->prix_enfant, 1, $actif, $f->id),
                ])),
            };
        }

        return $out;
    }

    private function categorie(string $nom, array $cats): string
    {
        $n = mb_strtolower($nom);
        foreach ($cats as $c) {
            if (str_contains($n, mb_strtolower($c))) {
                return $c;
            }
        }

        return in_array('Excursion', $cats, true) ? 'Excursion' : $cats[0];
    }
}
