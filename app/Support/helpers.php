<?php

use App\Models\Agency;
use App\Support\Tenant;
use Illuminate\Validation\Rule;

if (! function_exists('tenant_id')) {
    /**
     * Id de l'agence courante (du user connecté, ou de l'agence consultée
     * par un super_admin via X-Agency-Id).
     *
     * Retourne NULL uniquement pour un super_admin n'ayant pas sélectionné
     * d'agence (vue cross-agences).
     */
    function tenant_id(): ?int
    {
        return Tenant::id();
    }
}

if (! function_exists('current_agency')) {
    /**
     * Instance Agency de l'agence courante (peut retourner null pour super_admin).
     */
    function current_agency(): ?Agency
    {
        return Tenant::current();
    }
}

if (! function_exists('is_super_admin')) {
    /**
     * Le user courant est-il un super_admin de la plateforme ?
     */
    function is_super_admin(): bool
    {
        return Tenant::isSuperAdmin();
    }
}

if (! function_exists('existsInTenant')) {
    /**
     * Crée une règle de validation Laravel `exists:table,column` SCOPÉE par
     * l'agence courante.
     *
     * Remplace `exists:table,id` qui IGNORE le Global Scope multi-tenancy.
     * Sans ce helper, un user d'une agence A pourrait référencer dans son
     * formulaire un id appartenant à une agence B (faille d'isolation).
     *
     * Usage typique dans les FormRequest :
     *   'client_id'  => ['required', existsInTenant('clients')],
     *   'facture_id' => ['nullable',  existsInTenant('factures')],
     *
     * Si le tenant courant est NULL (super_admin sans agence sélectionnée),
     * la règle ne pose pas de filtre → comportement normal (existence globale).
     */
    function existsInTenant(string $table, string $column = 'id'): \Illuminate\Validation\Rules\Exists
    {
        $rule = Rule::exists($table, $column);

        $tenantId = tenant_id();
        if ($tenantId !== null) {
            $rule->where('agency_id', $tenantId);
        }

        return $rule;
    }
}
