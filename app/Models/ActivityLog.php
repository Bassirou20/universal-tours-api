<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class ActivityLog extends Model
{
    use BelongsToAgency;

    protected $fillable = [
        'agency_id', 'user_id', 'action', 'model_type', 'model_id',
        'description', 'changes', 'ip_address',
    ];

    protected $casts = [
        'changes' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Enregistre une activité.
     *
     * @param  string       $action       Code de l'action (login, create, update...)
     * @param  string       $description  Description lisible
     * @param  Model|null   $model        Modèle concerné (optionnel)
     * @param  array|null   $changes      Diff avant/après (optionnel)
     * @param  User|null    $user         User à logger (utile si Auth::user() est null,
     *                                    typiquement pendant le login avant l'auth Sanctum)
     */
    public static function record(
        string $action,
        string $description,
        ?Model $model = null,
        ?array $changes = null,
        ?User $user = null,
    ): void {
        // ── Résolution du user (priorité : argument explicite → Auth → null) ──
        $user = $user ?? Auth::user();
        $userId = $user?->id ?? Auth::id();

        // ── Résolution de l'agency_id (avec fallbacks robustes) ──
        $agencyId = $user?->agency_id
            ?? \App\Support\Tenant::id()
            ?? ($userId ? User::where('id', $userId)->value('agency_id') : null);

        // ── Skip silencieusement si on ne peut pas associer à une agence ──
        // Évite les crashes dans 3 cas légitimes :
        //  1. Super-admin sans agence sélectionnée (action cross-platform)
        //  2. Action avant authentification (ex: échec de login)
        //  3. Action depuis CLI sans tenant context
        if ($agencyId === null) {
            return;
        }

        static::create([
            'agency_id'  => $agencyId,
            'user_id'    => $userId,
            'action'     => $action,
            'model_type' => $model ? class_basename($model) : null,
            'model_id'   => $model?->getKey(),
            'description'=> mb_substr($description, 0, 255), // taille de la colonne
            'changes'    => $changes,
            'ip_address' => Request::ip(),
        ]);
    }
}
