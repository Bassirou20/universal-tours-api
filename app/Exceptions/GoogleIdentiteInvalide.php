<?php

namespace App\Exceptions;

use RuntimeException;

/** Jeton Google refusé : le message est destiné à l'utilisateur. */
class GoogleIdentiteInvalide extends RuntimeException
{
    public function __construct(string $message = "La connexion avec Google n'a pas pu être vérifiée. Réessayez.")
    {
        parent::__construct($message);
    }
}
