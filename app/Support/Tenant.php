<?php

namespace App\Support;

use App\Models\Agency;

/**
 * Container statique du "tenant courant" (= agence dont on consulte les données).
 *
 * Le tenant est défini en début de requête par le middleware SetTenantContext
 * et lu partout dans l'app via les helpers globaux tenant_id() / current_agency().
 *
 * Pour un super_admin qui consulte une autre agence, le tenant courant est
 * l'agence consultée (via le header X-Agency-Id), pas son propre agency_id.
 */
class Tenant
{
    /** @var int|null Id de l'agence courante (NULL = super_admin sans agence sélectionnée) */
    protected static ?int $currentAgencyId = null;

    /** @var Agency|null Cache de l'instance Agency pour éviter une nouvelle requête */
    protected static ?Agency $currentAgency = null;

    /** @var bool Le user courant est-il un super_admin ? */
    protected static bool $isSuperAdmin = false;

    /**
     * Définir l'agence courante (appelé par le middleware uniquement).
     */
    public static function set(?int $agencyId, bool $isSuperAdmin = false): void
    {
        static::$currentAgencyId = $agencyId;
        static::$currentAgency   = null; // reset cache
        static::$isSuperAdmin    = $isSuperAdmin;
    }

    /**
     * Réinitialiser (utile en tests / queue workers entre jobs).
     */
    public static function reset(): void
    {
        static::$currentAgencyId = null;
        static::$currentAgency   = null;
        static::$isSuperAdmin    = false;
    }

    /**
     * Id de l'agence courante (NULL possible si super_admin).
     */
    public static function id(): ?int
    {
        return static::$currentAgencyId;
    }

    /**
     * Y a-t-il une agence courante définie ?
     */
    public static function has(): bool
    {
        return static::$currentAgencyId !== null;
    }

    /**
     * Instance de l'agence courante (chargée à la demande).
     */
    public static function current(): ?Agency
    {
        if (static::$currentAgency === null && static::$currentAgencyId !== null) {
            static::$currentAgency = Agency::find(static::$currentAgencyId);
        }
        return static::$currentAgency;
    }

    /**
     * Le user courant est-il un super_admin ?
     */
    public static function isSuperAdmin(): bool
    {
        return static::$isSuperAdmin;
    }
}
