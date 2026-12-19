<?php

namespace App\Casts;

use App\Support\Coffre;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Numéro de document : chiffré en base, en clair dans l'application. Une empreinte, rangée
 * à côté dans `passeport_index`, permet de retrouver quelqu'un par son numéro exact.
 */
class Confidentiel implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return Coffre::ouvrir($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        $value = blank($value) ? null : (string) $value;
        $actuel = $attributes[$key] ?? null;
        // Même numéro déjà chiffré : rien ne change, la fiche n'est pas comptée comme modifiée
        $ferme = $value !== null && Coffre::estFermee($actuel) && Coffre::ouvrir($actuel) === $value ? $actuel : Coffre::fermer($value);

        return [$key => $ferme, 'passeport_index' => Coffre::empreinte($value) ?: null];
    }
}
