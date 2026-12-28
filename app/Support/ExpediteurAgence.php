<?php

namespace App\Support;

use App\Models\Agency;
use App\Models\User;

/**
 * Ce qu'un e-mail d'une agence à son client montre d'elle : nom, logo, coordonnées,
 * et l'adresse où arrivent les réponses (celle de l'agence, sinon celle du propriétaire).
 */
class ExpediteurAgence
{
    /** @return array{nom: string, logo: ?string, logo_hironda: bool, telephone: ?string, email: ?string, adresse: ?string} */
    public static function pour(Agency $agence): array
    {
        // Pas encore de logo : celui de Hironda, avec le nom de l'agence écrit dessous
        $sansLogo = ! $agence->logo_url;
        $logo = $sansLogo ? rtrim((string) config('app.url'), '/') . '/' . Agency::LOGO_PAR_DEFAUT : (string) $agence->logo_url;

        return [
            'nom' => (string) $agence->name,
            // Le logo s'affiche depuis son adresse publique, seulement en https (ou en local)
            'logo' => str_starts_with($logo, 'https://') || ! app()->isProduction() ? $logo : null,
            'logo_hironda' => $sansLogo,
            'telephone' => $agence->phone ?: null,
            'email' => self::reponses($agence),
            'adresse' => $agence->address ?: null,
        ];
    }

    /**
     * Le membre au nom duquel part un e-mail au client : celui qui suit le dossier, sinon celui
     * qui l'écrit. Null quand ce n'est personne de l'agence (support Hironda).
     */
    public static function signataire(Agency $agence, ?User $auteur, ?string $type = null, ?int $ficheId = null): ?User
    {
        return SuiviPar::membre((int) $agence->id, $type, $ficheId)
            ?? ($auteur && (int) $auteur->agency_id === (int) $agence->id ? $auteur : null);
    }

    /** L'adresse d'un membre où un client peut répondre : seulement si elle est confirmée. */
    public static function adresseDe(?User $membre): ?string
    {
        return $membre?->email && $membre->email_verified_at ? $membre->email : null;
    }

    /** L'adresse où le client répond : jamais celle de Hironda. */
    public static function reponses(Agency $agence): ?string
    {
        if ($agence->email_contact) {
            return $agence->email_contact;
        }
        $proprietaire = $agence->owner_id ? User::find($agence->owner_id) : null;

        return $proprietaire?->email
            ?: User::where('agency_id', $agence->id)->where('role', User::ROLE_OWNER)->value('email');
    }
}
