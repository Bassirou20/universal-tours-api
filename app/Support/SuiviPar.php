<?php

namespace App\Support;

use App\Models\Cotation;
use App\Models\DemandeVisa;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Le membre qui suit un dossier : celui qui l'a créé. C'est lui qui reçoit les rappels de ce
 * dossier avec les responsables, et c'est à son nom que part l'e-mail écrit au client.
 * Une vente importée n'a pas d'auteur : personne ne la suit, seuls les responsables l'ont.
 */
final class SuiviPar
{
    private const MODELES = [
        'reservation' => Reservation::class, 'visa' => DemandeVisa::class, 'inscription' => Inscription::class,
        'dossier' => Dossier::class, 'facture' => Facture::class, 'cotation' => Cotation::class,
    ];

    /** Ce qu'il faut charger avec des factures pour savoir qui les suit sans une requête par ligne. */
    public const VENTE = ['reservation', 'demandeVisa', 'inscription', 'dossier'];

    public static function types(): array
    {
        return array_keys(self::MODELES);
    }

    /** L'id du membre, ou null. Une facture est suivie par celui qui a fait la vente. */
    public static function id(?Model $fiche): ?int
    {
        if ($fiche instanceof Facture) {
            $fiche->loadMissing(self::VENTE);
            $vente = $fiche->reservation ?? $fiche->demandeVisa ?? $fiche->inscription ?? $fiche->dossier;
            $id = $vente?->created_by ?? $fiche->created_by;
        } else {
            $id = $fiche?->created_by;
        }

        return $id ? (int) $id : null;
    }

    /** Le membre qui suit cette fiche de l'agence en cours, s'il y travaille encore. */
    public static function membre(int $agencyId, ?string $type, ?int $ficheId): ?User
    {
        if (! $type || ! $ficheId || ! isset(self::MODELES[$type])) {
            return null;
        }
        $fiche = (self::MODELES[$type])::query()->where('agency_id', $agencyId)->find($ficheId);
        $id = self::id($fiche);

        return $id ? User::query()->where('agency_id', $agencyId)->where('actif', true)->find($id) : null;
    }

    /**
     * Qui reçoit quoi par e-mail : tout pour les responsables (et le comptable si c'est
     * de l'argent), ses propres dossiers pour chaque autre membre.
     *
     * @param  array<int, array{suivi_par: ?int}>  $items
     * @return array<int, array{0: User, 1: array}>
     */
    public static function repartir(int $agencyId, array $items, bool $comptable = false): array
    {
        $envois = [];
        foreach (User::query()->where('agency_id', $agencyId)->where('actif', true)->whereNotNull('email')->orderBy('id')->get() as $membre) {
            $siens = $membre->isAdmin() || ($comptable && $membre->isComptable())
                ? $items
                : array_values(array_filter($items, fn (array $i) => ($i['suivi_par'] ?? null) === $membre->id));
            if ($siens !== []) {
                $envois[] = [$membre, $siens];
            }
        }

        return $envois;
    }
}
