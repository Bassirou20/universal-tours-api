<?php

namespace App\Policies;

use App\Models\ClientAvoir;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ClientAvoirPolicy
{
    /**
     * Seul un responsable (owner) ou un administrateur peut supprimer un avoir.
     *
     * Auparavant le contrôleur exigeait `role === 'admin'`, ce qui bloquait à
     * tort le propriétaire de l'agence (role = owner). On s'appuie désormais sur
     * User::isAdmin() qui couvre owner ET admin.
     */
    /** Corriger la référence, la date ou les notes : même règle que la suppression. */
    public function update(User $user, ClientAvoir $avoir): Response
    {
        return $user->isAdmin()
            ? Response::allow()
            : Response::deny("Seul un administrateur peut modifier un mouvement d'avoir.");
    }

    public function delete(User $user, ClientAvoir $avoir): Response
    {
        return $user->isAdmin()
            ? Response::allow()
            : Response::deny("Seul un administrateur peut supprimer un avoir.");
    }
}
