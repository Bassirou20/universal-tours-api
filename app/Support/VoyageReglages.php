<?php

namespace App\Support;

use App\Models\Agency;

/** Réglages du module Voyages propres à chaque agence. */
class VoyageReglages
{
    public const DEFAUT = [
        'categories'   => ['Excursion', 'Circuit', 'Séjour', 'Oumrah', 'Hajj', 'Événement'],
        'numero_agent' => true, // un agent peut annoncer avec son propre numéro
        'delai_heures' => 72, // place gardée sans acompte avant d'alerter l'agence ; 0 = pas d'alerte
    ];

    public static function pour(?Agency $agence): array
    {
        $r = (array) ($agence?->voyage_reglages ?? []);
        $cats = collect((array) ($r['categories'] ?? self::DEFAUT['categories']))
            ->map(fn ($c) => trim((string) $c))->filter()->unique(fn ($c) => mb_strtolower($c))->values()->all();

        return [
            'categories'   => $cats ?: self::DEFAUT['categories'],
            'numero_agent' => (bool) ($r['numero_agent'] ?? true),
            'delai_heures' => max(0, min(720, (int) ($r['delai_heures'] ?? self::DEFAUT['delai_heures']))),
        ];
    }

    public static function regles(): array
    {
        return [
            'voyage_reglages'              => ['sometimes', 'array:categories,delai_heures,numero_agent'],
            'voyage_reglages.categories'   => ['required_with:voyage_reglages', 'array', 'min:1', 'max:20'],
            'voyage_reglages.categories.*' => ['required', 'string', 'max:60'],
            'voyage_reglages.numero_agent' => ['sometimes', 'boolean'],
            'voyage_reglages.delai_heures' => ['required_with:voyage_reglages', 'integer', 'min:0', 'max:720'],
        ];
    }
}
