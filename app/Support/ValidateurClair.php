<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * Messages de formulaire compréhensibles : le nom du champ tel qu'à l'écran, sa ligne quand il y
 * en a plusieurs, des dates en français et des tailles de fichier en Mo.
 */
class ValidateurClair extends Validator
{
    /** Comment nommer une ligne, selon la liste où elle se trouve. */
    private const LISTES = [
        'passengers' => 'voyageur', 'participants' => 'voyageur', 'voyageurs' => 'voyageur', 'personnes' => 'personne', 'demandeurs' => 'demandeur',
        'echeances' => 'échéance', 'formules' => 'formule', 'paiements' => 'paiement', 'modes' => 'paiement', 'prix' => 'tarif', 'tarifs' => 'tarif',
        'programme' => 'jour',
    ];

    public function getDisplayableAttribute($attribute)
    {
        $attribute = (string) $attribute;
        if (! str_contains($attribute, '.')) {
            $nom = (string) parent::getDisplayableAttribute($attribute);

            return mb_strtoupper(mb_substr($nom, 0, 1)) . mb_substr($nom, 1);
        }

        $parties = explode('.', $attribute);
        $champ = collect($parties)->reject(fn ($p) => is_numeric($p) || $p === '*')->last() ?? $attribute;
        $libelle = $this->translator->get("validation.attributes.{$champ}");
        if (! is_string($libelle) || $libelle === "validation.attributes.{$champ}") {
            $libelle = ucfirst(str_replace('_', ' ', $champ));
        }

        $ligne = '';
        foreach ($parties as $i => $p) {
            if (is_numeric($p)) {
                $ligne = ' (' . (self::LISTES[$parties[$i - 1] ?? ''] ?? 'ligne') . ' ' . ((int) $p + 1) . ')';
            }
        }

        return $libelle . $ligne;
    }

    /** « avant aujourd'hui », « avant le 12/01/2027 », « avant « Date de départ » » : sert aussi à après, au plus tôt, au plus tard. */
    protected function replaceBefore($message, $attribute, $rule, $parameters)
    {
        $p = (string) $parameters[0];
        $mots = ['today' => "aujourd'hui", 'now' => 'maintenant', 'tomorrow' => 'demain', 'yesterday' => 'hier'];
        $date = $mots[$p] ?? (strtotime($p) ? 'le ' . Carbon::parse($p)->format('d/m/Y') : '« ' . $this->getDisplayableAttribute($p) . ' »');

        return str_replace(':date', $date, $message);
    }

    protected function replaceMax($message, $attribute, $rule, $parameters)
    {
        $mo = str_replace('.', ',', (string) round((float) $parameters[0] / 1024, 1));

        return str_replace([':max', ':mo'], [$parameters[0], $mo], $message);
    }
}
