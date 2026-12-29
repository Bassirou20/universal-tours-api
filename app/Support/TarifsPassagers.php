<?php

namespace App\Support;

use App\Models\Participant;
use App\Models\Reservation;
use Illuminate\Support\Collection;

/**
 * Un tarif par passager sur un billet : chacun son prix d'achat et ses frais. Les montants de la
 * vente sont alors leur somme, calculée ici et jamais crue sur parole. Sans tarif, la vente garde
 * un seul prix pour tous les billets.
 */
class TarifsPassagers
{
    public const MANQUE = "Indiquez le prix d'achat de chaque passager, ou choisissez un seul prix pour tous les billets.";

    /** Tarifs saisis, dans l'ordre : le client qui voyage (à la création), puis les autres. */
    private static function saisis(array $data, bool $creation): Collection
    {
        $lignes = collect($data['passengers'] ?? [])->filter(fn ($p) => is_array($p) && trim((string) ($p['nom'] ?? '')) !== '')
            ->map(fn ($p) => ['achat' => $p['prix_achat'] ?? null, 'frais' => $p['frais'] ?? null])->values();
        if ($creation && ! empty($data['passenger'])) {
            $lignes->prepend(['achat' => null, 'frais' => null]);
        }
        if ($creation && (bool) ($data['passenger_is_client'] ?? true)) {
            $lignes->prepend(['achat' => $data['client_prix_achat'] ?? null, 'frais' => $data['client_frais'] ?? null]);
        }

        return $lignes;
    }

    /** Des tarifs pour certains passagers seulement : la somme serait fausse. */
    public static function incomplets(array $data, bool $creation): bool
    {
        $lignes = self::saisis($data, $creation);

        return $lignes->contains(fn ($l) => $l['achat'] !== null || $l['frais'] !== null) && $lignes->contains(fn ($l) => $l['achat'] === null);
    }

    /** Montants de la vente quand chaque passager a son tarif ; null sinon. Hors TVA, comme le prix envoyé. */
    public static function totaux(array $data, bool $creation): ?array
    {
        $lignes = self::saisis($data, $creation);
        if ($lignes->isEmpty() || $lignes->contains(fn ($l) => $l['achat'] === null)) {
            return null;
        }
        $achat = round((float) $lignes->sum(fn ($l) => (float) $l['achat']), 2);
        $frais = round((float) $lignes->sum(fn ($l) => (float) $l['frais']), 2);

        return ['montant_sous_total' => $achat, 'montant_taxes' => $frais, 'montant_total' => round($achat + $frais, 2)];
    }

    /** Colonnes du passager, depuis sa saisie. */
    public static function colonnes(mixed $achat, mixed $frais): array
    {
        return $achat === null ? ['prix_achat' => null, 'frais' => null]
            : ['prix_achat' => round((float) $achat, 2), 'frais' => round((float) $frais, 2)];
    }

    /**
     * Prix de chaque passager pour le client (achat et frais réunis, hors TVA), par numéro de
     * passager. Null si un tarif manque ou si leur somme n'est plus le prix de la vente.
     *
     * @return array<int, float>|null
     */
    public static function prix(Reservation $r, ?float $horsTva = null): ?array
    {
        $passagers = $r->type === Reservation::TYPE_BILLET_AVION ? $r->participants->where('role', 'passenger') : collect();
        if ($passagers->count() < 2 || $passagers->contains(fn (Participant $p) => $p->prix_achat === null)) {
            return null;
        }
        $prix = $passagers->mapWithKeys(fn (Participant $p) => [$p->id => round((float) $p->prix_achat + (float) $p->frais, 2)])->all();
        $horsTva ??= (float) $r->montant_total - (float) $r->montant_tva;

        return abs(array_sum($prix) - $horsTva) < 0.5 ? $prix : null;
    }
}
