<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Réponse du client sur la page de sa proposition : son accord, ou une question. */
class CotationReponse extends Model
{
    use BelongsToAgency;

    public const ACCORD = 'accord';
    public const QUESTION = 'question';

    protected $table = 'cotation_reponses';

    protected $fillable = ['agency_id', 'cotation_id', 'type', 'nom', 'message', 'formule', 'formule_nom', 'montant'];

    protected $hidden = ['agency_id', 'updated_at'];

    protected $casts = ['montant' => 'float'];

    public function cotation(): BelongsTo
    {
        return $this->belongsTo(Cotation::class);
    }
}
