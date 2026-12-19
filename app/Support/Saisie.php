<?php

namespace App\Support;

/** Contrôles de saisie communs à tous les formulaires (les mêmes que src/lib/saisie.ts côté site). */
final class Saisie
{
    /** Adresse complète, nom@domaine.extension : « a@b » ou « awa..d@x.com » sont refusées. */
    public const EMAIL = 'email:rfc,filter';

    /** Au moins 6 chiffres, et rien d'autre que + ( ) . , / ; - et des espaces. */
    public const TELEPHONE = 'regex:/^(?=(?:\D*\d){6})[+\d\s().,\/;-]+$/';
}
