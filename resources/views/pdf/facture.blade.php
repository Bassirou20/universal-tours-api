{{-- resources/views/pdf/facture.blade.php --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Facture {{ $facture->numero }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10px;
            color: #1a1a2e;
            background: #fff;
            line-height: 1.4;
        }

        .top-bar { background: #0f3460; height: 5px; width: 100%; }

        .page-wrap { padding: 16px 28px 72px 28px; }

        /* ── Header ── */
        .header-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .header-logo-cell { width: 180px; vertical-align: middle; }
        .header-logo-cell img { width: 150px; max-height: 48px; }
        .header-logo-cell .brand-fallback {
            font-size: 15px; font-weight: bold; color: #0f3460; letter-spacing: 1px;
        }
        .header-company-cell {
            vertical-align: middle; text-align: right;
            font-size: 9px; color: #444; line-height: 1.55;
        }
        .header-company-cell .company-name {
            font-size: 11px; font-weight: bold; color: #0f3460;
            display: block; margin-bottom: 1px;
        }

        .divider { border: none; border-top: 2px solid #0f3460; margin-bottom: 12px; }

        /* ── Titre ── */
        .invoice-title-row { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .invoice-title { font-size: 18px; font-weight: bold; color: #0f3460; letter-spacing: .4px; }
        .invoice-numero { font-size: 11px; color: #555; margin-top: 2px; }
        .status-badge {
            display: inline-block; padding: 4px 10px; border-radius: 3px;
            font-size: 10px; font-weight: bold; letter-spacing: .4px;
        }
        .status-paid     { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .status-partial  { background: #fff3cd; color: #856404; border: 1px solid #ffeaa7; }
        .status-unpaid   { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .status-draft    { background: #e2e3e5; color: #383d41; border: 1px solid #d6d8db; }

        /* ── Blocs info ── */
        .info-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .info-box {
            width: 50%; vertical-align: top;
            padding: 9px 12px;
            border: 1px solid #dde3ed; background: #f7f9fc;
        }
        .info-box-right { border-left: none; }
        .info-box-label {
            font-size: 8.5px; font-weight: bold; color: #0f3460;
            text-transform: uppercase; letter-spacing: .8px;
            margin-bottom: 5px; padding-bottom: 4px;
            border-bottom: 1px solid #dde3ed;
        }
        .info-line { margin-bottom: 2px; color: #333; }
        .info-line strong { color: #0f3460; }

        /* ── Table principale ── */
        .main-table { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        .main-table thead tr { background: #0f3460; color: #fff; }
        .main-table thead th {
            padding: 6px 8px; text-align: left;
            font-size: 9px; font-weight: bold; letter-spacing: .3px;
        }
        .main-table thead th.right { text-align: right; }
        .main-table thead th.center { text-align: center; }
        .main-table tbody tr { border-bottom: 1px solid #e8edf5; }
        .main-table tbody tr:nth-child(even) { background: #f7f9fc; }
        .main-table tbody td {
            padding: 6px 8px; vertical-align: top; color: #333;
        }
        .main-table tbody td.right { text-align: right; }
        .main-table tbody td.center { text-align: center; }
        .main-table tbody td.bold { font-weight: bold; }

        /* ── Participants ── */
        .section-title {
            font-size: 9px; font-weight: bold; color: #0f3460;
            text-transform: uppercase; letter-spacing: .8px;
            margin: 10px 0 5px 0; padding-bottom: 4px;
            border-bottom: 1px solid #0f3460;
        }
        .part-table { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        .part-table thead tr { background: #e8edf5; }
        .part-table thead th {
            padding: 5px 7px; text-align: left;
            font-size: 9px; font-weight: bold; color: #0f3460;
            border-bottom: 1px solid #c8d5e8;
        }
        .part-table tbody tr { border-bottom: 1px solid #eef1f6; }
        .part-table tbody td { padding: 4px 7px; font-size: 9px; color: #444; }
        .role-badge {
            display: inline-block; padding: 1px 5px;
            border-radius: 2px; font-size: 8px; font-weight: bold;
        }
        .role-adult    { background: #d1ecf1; color: #0c5460; }
        .role-child    { background: #fff3cd; color: #856404; }
        .role-passenger { background: #e2e3e5; color: #383d41; }
        .role-default  { background: #e8edf5; color: #0f3460; }

        /* ── Totaux ── */
        .totals-wrap { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .totals-spacer { width: 55%; }
        .totals-box { width: 45%; vertical-align: top; }
        .totals-table { width: 100%; border-collapse: collapse; border: 1px solid #dde3ed; }
        .totals-table td { padding: 5px 10px; border-bottom: 1px solid #eef1f6; font-size: 10px; }
        .totals-table .label { color: #555; }
        .totals-table .value { text-align: right; color: #222; font-weight: bold; }
        .totals-table .total-row { background: #0f3460; }
        .totals-table .total-row td { color: #fff; border-bottom: none; }
        .totals-table .paid-row { background: #d4edda; }
        .totals-table .paid-row td { color: #155724; }
        .totals-table .due-row { background: #fff3cd; }
        .totals-table .due-row td { color: #856404; }

        /* ── Mention légale ── */
        .legal-note { margin-top: 10px; font-size: 8.5px; color: #888; text-align: center; font-style: italic; }

        /* ── Signature ── */
        .signature-table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        .signature-cell { width: 40%; text-align: right; vertical-align: bottom; }
        .signature-box {
            display: inline-block; border-top: 1px solid #aaa;
            padding-top: 5px; font-size: 9px; color: #555; min-width: 130px;
        }

        /* ── Footer fixe ── */
        .footer {
            position: fixed; bottom: 0; left: 0; right: 0;
            background: #0f3460; color: #fff; font-size: 8.5px; padding: 7px 28px;
            line-height: 1.6;
        }
        .footer-inner { width: 100%; border-collapse: collapse; }
        .footer-left  { color: #b8c9e4; }
        .footer-right { text-align: right; color: #b8c9e4; }
        .footer-center { text-align: center; color: #fff; font-weight: bold; }
    </style>
</head>
<body>

@php
    $reservation  = $facture->reservation ?? null;
    $visa         = $facture->demandeVisa ?? null;
    $inscription  = $facture->inscription ?? null;
    $client       = $reservation?->client ?? $visa?->client ?? $inscription?->client ?? null;
    $participants = $reservation?->participants ?? collect();
    // Facture d'un dossier : une ligne par achat, le client du dossier
    $lignesDossier = $lignesDossier ?? null;
    $echeances     = $echeances ?? [];
    $dossierClient = $lignesDossier !== null ? $facture->dossier : null;
    if ($dossierClient) {
        $client = $dossierClient->client ?? $client;
    }
    if ($visa && $participants->isEmpty()) {
        // Demande de visa : les demandeurs tiennent lieu de participants
        $participants = $visa->demandeurs->map(fn ($d) => (object) [
            'nom'       => $d->nom,
            'prenom'    => $d->prenom,
            'age'       => $d->date_naissance ? $d->date_naissance->age : null,
            'passport'  => $d->passeport_numero,
            'role'      => 'demandeur',
            'remarques' => null,
        ]);
    }

    if ($inscription && $participants->isEmpty()) {
        $participants = $inscription->voyageurs->map(fn ($v) => (object) [
            'nom'       => $v->nom,
            'prenom'    => $v->prenom,
            'age'       => $v->date_naissance ? $v->date_naissance->age : null,
            'passport'  => $v->passeport_numero,
            'role'      => 'participant',
            'remarques' => null,
        ]);
    }
    // Voyage : le détail des tarifs convenus, puis la remise. Après une annulation, la
    // facture ne porte plus que la pénalité.
    $lignesVoyage = collect();
    if ($inscription && $inscription->statut === 'inscrit') {
        $lignesVoyage = $inscription->lignes->map(fn ($l) => (object) ['libelle' => $l->libelle, 'pu' => (float) $l->prix_unitaire, 'qte' => $l->quantite, 'total' => $l->prix_unitaire * $l->quantite]);
        if ($inscription->remise > 0) {
            $lignesVoyage->push((object) ['libelle' => 'Remise', 'pu' => -$inscription->remise, 'qte' => 1, 'total' => -$inscription->remise]);
        }
    }

    $pay          = $pay ?? null;
    $percentPaid  = (int) ($pay['percent'] ?? 0);

    $total     = (float) ($facture->montant_total ?? $facture->montant_ttc ?? $facture->total ?? 0);
    $sousTotal = (float) ($facture->montant_sous_total ?? $facture->montant_ht ?? $total);
    $taxes     = (float) ($facture->montant_taxes ?? $facture->montant_tva ?? 0);
    // Document remis au client : un seul montant (le total), aucune décomposition
    // prix d'achat / frais, ni passeport ni remarque interne.
    $sousTotal   = $total;
    $penaliteSeule = ($facture->nature ?? 'dossier') === 'penalite';
    // TVA de l'agence (sur ses frais, ajoutée au prix) : les lignes sont hors TVA, puis TVA et TTC
    $tva     = $penaliteSeule ? 0.0 : (float) ($facture->montant_tva ?? 0);
    $horsTva = $total - $tva;
    if ($tva > 0) {
        $sousTotal = $horsTva;
    }
    if ($penaliteSeule) {
        $lignesVoyage = collect();
    }
    $paid      = (float) ($pay['paid'] ?? 0);
    $remaining = (float) ($pay['remaining'] ?? 0);

    // L'état vient de l'argent reçu, pas d'un libellé enregistré
    [$statusClass, $statusLabel] = match (true) {
        $facture->statut === 'annule'    => ['status-draft', 'ANNULÉE'],
        $facture->statut === 'brouillon' => ['status-draft', 'BROUILLON'],
        $total - $paid <= 0.5            => ['status-paid', 'PAYÉE'],
        $paid > 0.5                      => ['status-partial', 'PARTIELLEMENT PAYÉE'],
        default                          => ['status-unpaid', 'À RÉGLER'],
    };
    $echeance = $facture->due_date ? \Carbon\Carbon::parse($facture->due_date)->format('d/m/Y') : 'Règlement immédiat';

    $reservationRef  = $reservation?->reference ?? $visa?->reference ?? $inscription?->reference ?? '—';
    $reservationType = $reservation?->type_label ?? ($reservation?->type ?? ($visa ? 'Demande de visa' : ($inscription ? ($inscription->depart?->voyage?->categorie ?? 'Voyage') : '—')));
    $produitNom      = $reservation?->produit?->nom ?? null;
    $forfaitNom      = $reservation?->forfait?->nom ?? null;
    $visaLibelle     = $visa
        ? trim('Visa ' . str_replace('_', ' ', (string) $visa->type_visa)) . ', ' . $visa->pays_destination
        : null;
    $description     = implode(', ', array_filter([$visa ? $visaLibelle : $reservationType, $inscription?->intitule(), $inscription && $inscription->statut === 'annulee' ? "Pénalité d'annulation" : null, $produitNom, $forfaitNom]));
    if ($penaliteSeule) {
        $description = 'Pénalité : ' . $description;
    }
    if ($dossierClient) {
        $reservationRef  = $dossierClient->reference ?: $facture->numero;
        $reservationType = 'Dossier' . ($dossierClient->titre ? ', ' . $dossierClient->titre : '');
        $description     = '';
    }

    // Ligne de facture : prix par demandeur × nombre de demandeurs pour un visa
    $ligneQte  = $visa && ! $penaliteSeule ? max(1, $visa->demandeurs->count()) : 1;
    $lignePU   = round($sousTotal / $ligneQte, 2);

    $dateFacture = $facture->date_facture
        ? \Carbon\Carbon::parse($facture->date_facture)->format('d/m/Y')
        : date('d/m/Y');

    $clientName = $client
        ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? ''))
        : '—';

    $hasParticipants = $participants->isNotEmpty();

    if (! function_exists('roleBadgeClass')) {
    function roleBadgeClass(string $role): string {
        return match(strtolower($role)) {
            'adult', 'adulte'                   => 'role-adult',
            'child', 'enfant'                   => 'role-child',
            'passenger', 'passager', 'demandeur', 'beneficiary', 'beneficiaire' => 'role-passenger',
            default                             => 'role-default',
        };
    }
    }
    if (! function_exists('roleLabel')) {
    function roleLabel(string $role): string {
        return match(strtolower($role)) {
            'adult', 'adulte'       => 'Adulte',
            'child', 'enfant'       => 'Enfant',
            'passenger', 'passager' => 'Passager',
            'demandeur'             => 'Demandeur',
            'beneficiary', 'beneficiaire' => 'Bénéficiaire',
            default                 => ucfirst($role) ?: 'Participant',
        };
    }
    }
@endphp

@php
    // Variables agence (re-déclarées ici car Blade les évalue avant le bloc HEADER ci-dessous).
    // Le bloc HEADER les redéfinira mais on a besoin de la couleur tout de suite pour la top-bar.
    $_topAgencyColor = $agency->primary_color ?? '#052468';
@endphp
<div class="top-bar" style="background: {{ $_topAgencyColor }};"></div>

<div class="page-wrap">

    {{-- ── HEADER (personnalisé par agence) ── --}}
    @php
        // Uniquement les informations de l'agence émettrice : un champ vide
        // n'est pas affiché (plus de valeurs Universal Tours par défaut).
        $agencyName    = $agency->name           ?? '';
        $agencyAddress = $agency->address        ?? '';
        $agencyPhone   = $agency->phone          ?? '';
        $agencyEmail   = $agency->email_contact  ?? '';
        $agencyLegal   = $agency->legal_mentions ?? '';
        $agencyColor   = $agency->primary_color  ?? '#052468';
        $payMethods    = $agency?->paymentMethods() ?? [];
    @endphp

    <table class="header-table">
        <tr>
            <td class="header-logo-cell">
                @if($logoPath && file_exists($logoPath))
                    <img src="{{ $logoPath }}" alt="{{ $agencyName }}">
                @else
                    <div class="brand-fallback" style="color: {{ $agencyColor }};">{{ strtoupper($agencyName) }}</div>
                @endif
            </td>
            <td class="header-company-cell">
                <span class="company-name" style="color: {{ $agencyColor }};">{{ strtoupper($agencyName) }}</span>
                @if($agencyAddress){{ $agencyAddress }}<br>@endif
                @if($agencyPhone || $agencyEmail)
                    @if($agencyPhone)Tél : {{ $agencyPhone }}@endif
                    @if($agencyPhone && $agencyEmail) &nbsp;|&nbsp; @endif
                    @if($agencyEmail){{ $agencyEmail }}@endif<br>
                @endif
                @if($agencyLegal){{ $agencyLegal }}<br>@endif
            </td>
        </tr>
    </table>

    <hr class="divider">

    {{-- ── TITRE + STATUT ── --}}
    <table class="invoice-title-row">
        <tr>
            <td>
                <div class="invoice-title">FACTURE</div>
                <div class="invoice-numero">N° {{ $facture->numero }}</div>
            </td>
            <td style="text-align:right; vertical-align:middle;">
                <span class="status-badge {{ $statusClass }}">{{ $statusLabel }}</span>
            </td>
        </tr>
    </table>

    {{-- ── INFOS FACTURE + CLIENT ── --}}
    <table class="info-table">
        <tr>
            <td class="info-box">
                <div class="info-box-label">Informations facture</div>
                <div class="info-line"><strong>Date :</strong> {{ $dateFacture }}</div>
                <div class="info-line"><strong>Échéance :</strong> {{ $echeance }}</div>
                <div class="info-line"><strong>Référence :</strong> {{ $reservationRef }}</div>
                @if($reservationType !== '—')
                    <div class="info-line"><strong>Type :</strong> {{ $reservationType }}</div>
                @endif
                @if($forfaitNom)
                    <div class="info-line"><strong>Forfait :</strong> {{ $forfaitNom }}</div>
                @endif
            </td>
            <td class="info-box info-box-right">
                <div class="info-box-label">Client</div>
                @if($client)
                    <div class="info-line" style="font-weight:bold; font-size:11px;">{{ $clientName }}</div>
                    @if($client->adresse)
                        <div class="info-line">{{ $client->adresse }}</div>
                    @endif
                    @if($client->pays)
                        <div class="info-line">{{ $client->pays }}</div>
                    @endif
                    @if($client->telephone)
                        <div class="info-line"><strong>Tél :</strong> {{ $client->telephone }}</div>
                    @endif
                    @if($client->email)
                        <div class="info-line"><strong>Email :</strong> {{ $client->email }}</div>
                    @endif
                @else
                    <div class="info-line">—</div>
                @endif
            </td>
        </tr>
    </table>

    {{-- ── LIGNES DE PRESTATION ── --}}
    <div class="section-title">Détail de la prestation</div>
    <table class="main-table">
        <thead>
            <tr>
                <th style="width:18%">Référence</th>
                <th>Description</th>
                <th class="right" style="width:18%">Prix unitaire</th>
                <th class="center" style="width:8%">Qté</th>
                <th class="right" style="width:18%">Total</th>
            </tr>
        </thead>
        <tbody>
            @if($lignesDossier !== null)
            @foreach($lignesDossier as $l)
            <tr>
                <td class="bold">{{ $l['reference'] }}</td>
                <td>{{ $l['libelle'] }}</td>
                <td class="right">{{ number_format($l['montant'] - ($l['tva'] ?? 0), 0, ',', ' ') }} FCFA</td>
                <td class="center">1</td>
                <td class="right bold">{{ number_format($l['montant'] - ($l['tva'] ?? 0), 0, ',', ' ') }} FCFA</td>
            </tr>
            @endforeach
            @else
            @foreach($lignesVoyage as $k => $l)
            <tr>
                <td class="bold">{{ $k === 0 ? $reservationRef : '' }}</td>
                <td>@if($k === 0){{ $description }}<br>@endif{{ $l->libelle }}</td>
                <td class="right">{{ number_format($l->pu, 0, ',', ' ') }} FCFA</td>
                <td class="center">{{ $l->qte }}</td>
                <td class="right bold">{{ number_format($l->total, 0, ',', ' ') }} FCFA</td>
            </tr>
            @endforeach
            @if($lignesVoyage->isEmpty())
            <tr>
                <td class="bold">{{ $reservationRef }}</td>
                <td>
                    {{ $description ?: $reservationType }}
                    @if($hasParticipants)
                        <br><span style="font-size:8.5px; color:#777;">{{ $participants->count() }} {{ $visa ? 'demandeur(s)' : 'participant(s)' }}</span>
                    @endif
                </td>
                <td class="right">{{ number_format($lignePU, 0, ',', ' ') }} FCFA</td>
                <td class="center">{{ $ligneQte }}</td>
                <td class="right bold">{{ number_format($sousTotal, 0, ',', ' ') }} FCFA</td>
            </tr>
            @endif
            @endif
        </tbody>
    </table>

    {{-- ── PARTICIPANTS ── --}}
    @if($hasParticipants && $lignesDossier === null)
    <div class="section-title">{{ $visa ? 'Demandeurs' : 'Participants / Passagers' }}</div>
    <table class="part-table">
        <thead>
            <tr>
                <th style="width:5%">#</th>
                <th style="width:25%">Nom</th>
                <th style="width:22%">Prénom</th>
                <th style="width:8%">Âge</th>
                <th style="width:12%">Rôle</th>
            </tr>
        </thead>
        <tbody>
            @foreach($participants as $i => $p)
            <tr>
                <td style="color:#999;">{{ $i + 1 }}</td>
                <td>{{ $p->nom ?? '—' }}</td>
                <td>{{ $p->prenom ?? '—' }}</td>
                <td>{{ $p->age ? $p->age . ' ans' : '—' }}</td>
                <td>
                    <span class="role-badge {{ roleBadgeClass($p->role ?? '') }}">
                        {{ roleLabel($p->role ?? '') }}
                    </span>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    {{-- ── TOTAUX ── --}}
    <table class="totals-wrap">
        <tr>
            <td class="totals-spacer"></td>
            <td class="totals-box">
                <table class="totals-table">
                    @if($tva > 0)
                    <tr>
                        <td class="label">Total hors TVA</td>
                        <td class="value">{{ number_format($horsTva, 0, ',', ' ') }} FCFA</td>
                    </tr>
                    <tr>
                        <td class="label">TVA{{ $facture->tva_taux ? ' ' . \App\Support\Tva::libelle($facture->tva_taux) : '' }} sur les frais de service</td>
                        <td class="value">{{ number_format($tva, 0, ',', ' ') }} FCFA</td>
                    </tr>
                    @endif
                    <tr class="total-row">
                        <td class="label" style="font-weight:bold; font-size:11px;">{{ $tva > 0 ? 'Total TTC' : 'Total' }}</td>
                        <td class="value" style="font-size:11px;">{{ number_format($total, 0, ',', ' ') }} FCFA</td>
                    </tr>
                    @if($pay && $paid > 0)
                    <tr class="paid-row">
                        <td class="label">Montant versé ({{ $percentPaid }}%)</td>
                        <td class="value">{{ number_format($paid, 0, ',', ' ') }} FCFA</td>
                    </tr>
                    @endif
                    @if($pay && $remaining > 0)
                    <tr class="due-row">
                        <td class="label" style="font-weight:bold;">Reste à régler</td>
                        <td class="value" style="font-weight:bold;">{{ number_format($remaining, 0, ',', ' ') }} FCFA</td>
                    </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    {{-- ── ÉCHÉANCIER : paiement en plusieurs fois ── --}}
    @if(count($echeances) > 0)
    <div class="section-title">Échéancier</div>
    <table class="main-table">
        <thead>
            <tr>
                <th style="width:18%">Date</th>
                <th>Échéance</th>
                <th class="right" style="width:18%">Montant</th>
                <th class="right" style="width:18%">Reste</th>
                <th class="center" style="width:14%">État</th>
            </tr>
        </thead>
        <tbody>
            @foreach($echeances as $e)
            <tr>
                <td>{{ \Carbon\Carbon::parse($e['date'])->format('d/m/Y') }}</td>
                <td>{{ $e['libelle'] ?: 'Versement ' . $loop->iteration }}</td>
                <td class="right">{{ number_format($e['montant'], 0, ',', ' ') }} FCFA</td>
                <td class="right">{{ $e['reste'] > 0 ? number_format($e['reste'], 0, ',', ' ') . ' FCFA' : '' }}</td>
                <td class="center">{{ ['payee' => 'Payée', 'partielle' => 'Entamée', 'a_venir' => 'À venir', 'en_retard' => 'En retard'][$e['etat']] ?? '' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    {{-- ── MODES DE PAIEMENT (uniquement si reste à payer) ── --}}
    @if((($pay && $remaining > 0) || !$pay) && count($payMethods) > 0)
    <table style="width:100%; border-collapse:collapse; margin-top:10px; margin-bottom:8px;">
        <tr>
            <td style="border:1px solid #dde3ed; background:#f7f9fc; padding:9px 12px; border-radius:3px;">
                <div style="font-size:9.5px; font-weight:bold; color:#0f3460; margin-bottom:5px; letter-spacing:.3px;">
                    MODES DE PAIEMENT ACCEPTÉS
                </div>
                <table style="width:100%; border-collapse:collapse; font-size:9px; color:#444;">
                    @foreach(array_chunk($payMethods, 2, true) as $row)
                    <tr>
                        @foreach($row as $label => $value)
                        <td style="width:50%; padding:2px 0;">
                            <strong>{{ $label }}</strong> : {{ $value }}
                        </td>
                        @endforeach
                        @if(count($row) < 2)<td style="width:50%;"></td>@endif
                    </tr>
                    @endforeach
                </table>
                <div style="margin-top:6px; padding-top:5px; border-top:1px dashed #cbd5e0; font-size:8.5px; color:#666;">
                    Merci de mentionner la référence <strong>{{ $facture->numero }}</strong> lors de tout paiement.
                </div>
            </td>
        </tr>
    </table>
    @endif

    {{-- ── SIGNATURE (cachet de l'agence s'il est enregistré) ── --}}
    @php $cachet = ($agency ?? null)?->cachetFilePath(); @endphp
    <table class="signature-table">
        <tr>
            <td style="vertical-align:bottom; font-size:9px; color:#666;">
            </td>
            <td class="signature-cell">
                <div class="signature-box">
                    La Direction<br>
                    @if($cachet)
                        <img src="{{ $cachet }}" alt="Cachet et signature" style="max-width:150px; max-height:80px; margin-top:4px;">
                    @else
                        <span style="font-size:8.5px; color:#aaa;">Cachet &amp; Signature</span>
                    @endif
                </div>
            </td>
        </tr>
    </table>

</div>

{{-- ── FOOTER FIXE (personnalisé par agence) ── --}}
<div class="footer" style="background: {{ $agencyColor ?? '#052468' }};">
    @if(!empty($agency?->invoice_footer))
        {{-- L'agence a défini un footer personnalisé → on l'utilise tel quel --}}
        <div style="color:#fff; text-align:center; padding: 6px 0; font-size:9.5px; line-height:1.5;">
            {!! nl2br(e($agency->invoice_footer)) !!}
        </div>
    @else
        {{-- Footer par défaut basé sur les infos de l'agence --}}
        <table class="footer-inner">
            <tr>
                <td class="footer-left" style="width:50%;">
                    <strong style="color:#fff;">{{ strtoupper($agencyName) }}</strong><br>
                    {{ $agencyAddress }}
                    @if($agencyLegal)<br>{{ $agencyLegal }}@endif
                </td>
                <td class="footer-right" style="width:50%; text-align:right;">
                    @if($agencyPhone)
                        Tél : {{ $agencyPhone }}<br>
                    @endif
                    @if($agencyEmail)
                        {{ $agencyEmail }}<br>
                    @endif
                    Facture {{ $facture->numero }}
                </td>
            </tr>
        </table>
    @endif
</div>

</body>
</html>
