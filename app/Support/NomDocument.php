<?php

namespace App\Support;

use App\Models\ClientAvoir;
use App\Models\Cotation;
use App\Models\DepartPrestation;
use App\Models\Dossier;
use App\Models\Facture;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\Reservation;
use App\Models\VoyageDepart;
use App\Observers\PaiementObserver;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Le nom du fichier quand on enregistre un PDF : « Facture FAC-20261222-AB12CD - Awa Diop.pdf »
 * plutôt qu'un identifiant. Le même nom sert au bouton « PDF » de l'appli, à l'e-mail et à
 * WhatsApp ({@see PiecesClient}).
 */
class NomDocument
{
    /** « Quoi numéro - pour qui.pdf », sans les caractères que Windows refuse. */
    public static function fichier(string $quoi, ?string $numero = null, ?string $qui = null): string
    {
        $nom = implode(' - ', array_filter([trim($quoi . ' ' . trim((string) $numero)), trim((string) $qui)]));
        $nom = (string) preg_replace('/[\x00-\x1F\x7F\\\\\/:*?"<>|%]+/u', ' ', $nom);
        $nom = trim((string) preg_replace('/\s+/u', ' ', $nom), " .-");

        return (mb_substr($nom, 0, 120) ?: 'Document') . '.pdf';
    }

    public static function facture(Facture $f): string
    {
        return self::fichier('Facture', $f->numero, PaiementObserver::contexte($f)[0]);
    }

    /** Le numéro est celui imprimé sur le reçu (RecuPdf). */
    public static function recu(Paiement $p, Facture $f): string
    {
        return self::fichier('Reçu', str_pad((string) $p->id, 5, '0', STR_PAD_LEFT), PaiementObserver::contexte($f)[0]);
    }

    public static function avoir(ClientAvoir $a): string
    {
        $a->loadMissing('client');

        return self::fichier('Reçu', 'A' . str_pad((string) $a->id, 5, '0', STR_PAD_LEFT), self::client($a->client));
    }

    public static function devis(Reservation $r, string $numero): string
    {
        $r->loadMissing('client');

        return self::fichier('Devis', $numero, self::client($r->client));
    }

    public static function proposition(Cotation $c): string
    {
        $c->loadMissing('client');

        return self::fichier('Proposition', $c->reference ?: (string) $c->id, self::client($c->client) ?: $c->titre);
    }

    public static function carnet(Inscription $i): string
    {
        $i->loadMissing('client');

        return self::fichier('Carnet de voyage', $i->reference, self::client($i->client));
    }

    public static function carnetDossier(Dossier $d): string
    {
        $d->loadMissing('client');

        return self::fichier('Carnet de voyage', $d->reference, self::client($d->client));
    }

    public static function bonReservation(Reservation $r, string $numero): string
    {
        $r->loadMissing('client');

        return self::fichier("Bon d'échange", $numero, self::client($r->client));
    }

    public static function bonPrestation(DepartPrestation $p): string
    {
        return self::fichier("Bon d'échange", $p->bon_numero, $p->bon_destinataire);
    }

    /** Liste d'un départ : « Liste des inscrits - Casamance 2026-12-28.pdf ». */
    public static function depart(string $quoi, VoyageDepart $d): string
    {
        $d->loadMissing('voyage');

        return self::fichier($quoi, null, trim(($d->voyage?->nom ?? '') . ' ' . $d->date_depart?->format('Y-m-d')));
    }

    /** Pose le nom sur le PDF : affiché dans l'onglet, gardé quand on l'enregistre. */
    public static function nommer(Response $reponse, string $nom): Response
    {
        $reponse->headers->set('Content-Disposition', self::disposition($nom));

        return $reponse;
    }

    public static function disposition(string $nom): string
    {
        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $nom, str_replace(['%', '/', '\\'], '', \Illuminate\Support\Str::ascii($nom)) ?: 'document.pdf');
    }

    /** Le nom porté par une réponse PDF (filename* d'abord, accents compris). */
    public static function depuis(Response $reponse): ?string
    {
        $entete = (string) $reponse->headers->get('Content-Disposition');
        if ($entete === '') {
            return null;
        }
        $parts = HeaderUtils::combine(HeaderUtils::split($entete, ';='));
        if (isset($parts['filename*']) && preg_match("/^utf-8''(.+)$/i", (string) $parts['filename*'], $m)) {
            return rawurldecode($m[1]);
        }

        return isset($parts['filename']) ? (string) $parts['filename'] : null;
    }

    private static function client($c): ?string
    {
        return $c ? (trim("{$c->prenom} {$c->nom}") ?: null) : null;
    }
}
