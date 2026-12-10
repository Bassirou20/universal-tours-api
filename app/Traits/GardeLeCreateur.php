<?php

namespace App\Traits;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Membre de l'équipe qui a créé l'enregistrement, pour que le propriétaire
 * sache qui fait quoi dans son agence.
 *
 * - À la création, la colonne (`created_by` par défaut) reçoit la personne
 *   connectée si rien n'est fourni. Sans personne connectée (import, tâche
 *   automatique, client sur son lien de suivi), elle reste vide : on n'invente
 *   pas d'auteur.
 * - La colonne n'est pas dans `$fillable` : un formulaire ne peut pas la changer.
 * - `createur()` donne le membre, `creePar()` filtre une liste.
 *
 * Un modèle dont la colonne porte un autre nom (paiements, avoirs : `user_id`)
 * déclare `public const COLONNE_CREATEUR = 'user_id';`.
 */
trait GardeLeCreateur
{
    /** Le membre renvoyé avec une fiche : son nom et sa photo, rien d'autre. */
    public const AVEC_CREATEUR = 'createur:id,prenom,nom,photo_path';

    protected static function bootGardeLeCreateur(): void
    {
        static::creating(function ($model) {
            $colonne = static::colonneCreateur();
            if (blank($model->getAttribute($colonne)) && ($id = Auth::id())) {
                $model->setAttribute($colonne, $id);
            }
        });
    }

    public static function colonneCreateur(): string
    {
        return defined(static::class . '::COLONNE_CREATEUR') ? static::COLONNE_CREATEUR : 'created_by';
    }

    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, static::colonneCreateur());
    }

    /** Filtre « créé par ce membre » ; sans membre choisi, la liste reste entière. */
    public function scopeCreePar(Builder $query, ?int $userId): Builder
    {
        return $userId ? $query->where($this->qualifyColumn(static::colonneCreateur()), $userId) : $query;
    }
}
