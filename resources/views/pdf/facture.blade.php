{{-- resources/views/pdf/facture.blade.php : modèle choisi le 2026-12-15, inspiré de la proforma de l'agence --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Facture {{ $facture->numero }}</title>
    <style>
        @page { margin: 26px 34px 78px 34px; }
        body { margin: 0; font-family: Helvetica, Arial, sans-serif; font-size: 10px; color: #000; line-height: 1.35; }
        div, p, table { margin: 0; }
        table { border-collapse: collapse; width: 100%; }

        .logo { text-align: center; margin: 2px 0 14px 0; }
        .logo img { max-width: 330px; max-height: 120px; }
        .logo .nom-agence { font-size: 26px; font-weight: bold; letter-spacing: 2px; }

        .cadre { border: 1px solid #000; padding: 10px 12px 12px 12px; }
        .entete td { vertical-align: top; }
        .titre { text-align: right; font-size: 16px; font-weight: bold; padding-right: 30px; }
        .dates { text-align: right; font-size: 10px; font-weight: bold; padding: 12px 30px 14px 0; line-height: 1.6; }
        .tampon { display: inline-block; border: 2px solid; padding: 4px 9px; font-size: 10px; font-weight: bold; letter-spacing: .5px; }
        .t-payee { color: #1e6b34; border-color: #1e6b34; }
        .t-due { color: #a14b00; border-color: #a14b00; }
        .t-annulee { color: #b91c1c; border-color: #b91c1c; }
        .t-brouillon { color: #555; border-color: #555; }

        .parties td { border: 1px solid #000; vertical-align: top; padding: 9px 8px; width: 50%; }
        .agence { font-size: 8.5px; line-height: 1.5; }
        .client { font-size: 10px; font-weight: bold; line-height: 1.8; }

        .lignes th { background: #a6a6a6; border: 1px solid #000; text-align: left; padding: 4px 5px; font-size: 10px; }
        .lignes td { border-left: 1px solid #000; border-right: 1px solid #000; padding: 4px 5px; vertical-align: top; font-size: 11px; }
        .lignes td.ref { font-size: 8.5px; line-height: 1.4; }
        .lignes td.desc { font-size: 11px; line-height: 1.5; }
        .lignes td.desc.gras { font-weight: bold; }
        .lignes td.desc .sous { font-weight: normal; font-size: 10px; }
        .lignes td.prix { font-weight: bold; font-size: 11.5px; white-space: nowrap; }
        .lignes td.c { text-align: center; }
        .lignes tr.fin td { border-bottom: 1px solid #000; height: 18px; }
        .lignes td.vide { border: none; }
        .lignes td.case { border: 1px solid #000; padding: 6px 6px; vertical-align: middle; font-size: 9px; font-weight: bold; }
        .lignes td.somme { border: 1px solid #000; padding: 6px 6px; vertical-align: middle; text-align: center; font-weight: bold; font-size: 13px; white-space: nowrap; }
        .lignes td.somme.petit { font-size: 11px; font-weight: normal; }
        .lignes td.arrete { border: none; font-weight: bold; font-size: 10px; padding: 12px 0 12px 0; }

        .section { font-size: 10px; font-weight: bold; margin: 16px 0 5px 0; }
        .echeances th { background: #a6a6a6; border: 1px solid #000; text-align: left; padding: 4px 5px; font-size: 9.5px; }
        .echeances td { border: 1px solid #000; padding: 4px 5px; font-size: 9.5px; }

        .direction { margin-top: 22px; }
        /* « La Direction » et, centré juste dessous, le cachet de l'agence */
        .direction td.signe { width: 40%; text-align: center; font-size: 11px; }
        .direction img { max-width: 160px; max-height: 85px; margin-top: 4px; }

        .pied { position: fixed; bottom: -56px; left: 0; right: 0; text-align: center; font-family: 'Times New Roman', serif; font-size: 8px; color: #333; border-top: 1px solid #000; padding-top: 3px; line-height: 1.4; }
        .pied b { color: #000; }
    </style>
</head>
<body>

@php
    $reservation   = $facture->reservation ?? null;
    $visa          = $facture->demandeVisa ?? null;
    $inscription   = $facture->inscription ?? null;
    $client        = $reservation?->client ?? $visa?->client ?? $inscription?->client ?? null;
    $lignesDossier = $lignesDossier ?? null;
    $echeances     = $echeances ?? [];
    if ($lignesDossier !== null && $facture->dossier) {
        $client = $facture->dossier->client ?? $client;
    }

    $pay       = $pay ?? null;
    $total     = (float) ($facture->montant_total ?? 0);
    // Un seul montant pour le client : jamais le prix d'achat ni les frais. La TVA de l'agence
    // (sur ses frais) n'apparaît que si elle est appliquée.
    $penaliteSeule = ($facture->nature ?? 'dossier') === 'penalite';
    $tva       = $penaliteSeule ? 0.0 : (float) ($facture->montant_tva ?? 0);
    $avecTva   = $tva > 0;
    $horsTva   = $total - $tva;
    $paid      = (float) ($pay['paid'] ?? 0);
    $remaining = (float) ($pay['remaining'] ?? max(0, $total - $paid));

    // L'état vient de l'argent reçu, pas d'un libellé enregistré
    [$etatClasse, $etatLibelle] = match (true) {
        $facture->statut === 'annule'    => ['t-annulee', 'ANNULÉE'],
        $facture->statut === 'brouillon' => ['t-brouillon', 'BROUILLON'],
        $total - $paid <= 0.5            => ['t-payee', 'PAYÉE'],
        $paid > 0.5                      => ['t-due', 'PARTIELLEMENT PAYÉE'],
        default                          => ['t-due', 'À RÉGLER'],
    };
    // Une facture annulée ou en brouillon le dit toujours ; « Payée », « À régler »… seulement si l'agence le veut
    $montrerEtat = in_array($facture->statut, ['annule', 'brouillon'], true) || ($agency->facture_afficher_statut ?? false);
    $dateFacture = $facture->date_facture ? \Carbon\Carbon::parse($facture->date_facture)->format('d/m/Y') : date('d/m/Y');
    $echeance    = $facture->due_date ? \Carbon\Carbon::parse($facture->due_date)->format('d/m/Y') : null;

    $lignes = \App\Support\LignesFacturePdf::construire($facture, $lignesDossier, $horsTva, $tva);
    $fmt = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $lettres = \App\Support\MontantEnLettres::somme($total, $agency->currency ?? 'XOF');

    $clientNom  = $client ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) : '—';
    $clientAdr  = $client ? implode(', ', array_filter([$client->adresse ?? null, $client->pays ?? null])) : '';
    $codeClient = $client ? 'C' . str_pad((string) $client->id, 4, '0', STR_PAD_LEFT) : null;

    // Uniquement les informations de l'agence émettrice ; un champ vide n'est pas affiché
    $agencyName    = $agency->name           ?? '';
    $agencyAddress = $agency->address        ?? '';
    $agencyPhone   = $agency->phone          ?? '';
    $agencyEmail   = $agency->email_contact  ?? '';
    $agencyLegal   = $agency->legal_mentions ?? '';
    $agencyColor   = $agency->primary_color  ?? '#052468';
    $virement      = $agency->paiement_virement ?? '';
    $mobile        = $agency->paiement_mobile ?? '';
    $cachet        = ($agency ?? null)?->cachetFilePath();
    $nbCol         = $avecTva ? 6 : 5;
@endphp

{{-- Pied de page, répété sur chaque page --}}
<div class="pied">
    @if(!empty($agency?->invoice_footer))
        {!! nl2br(e($agency->invoice_footer)) !!}
    @else
        <b>{{ mb_strtoupper($agencyName) }}</b>@if($agencyAddress) – Siège social : {{ $agencyAddress }}@endif<br>
        {{ implode(' / ', array_filter([$agencyLegal, $agencyPhone ? 'Contact : ' . $agencyPhone : null, $agencyEmail ? 'Email : ' . $agencyEmail : null])) }}
        @if($virement || $mobile)
            <br>{{ implode(' / ', array_filter([$virement ? 'Compte bancaire : ' . $virement : null, $mobile ? 'Paiement mobile : ' . $mobile : null])) }}
        @endif
    @endif
</div>

<div class="logo">
    @if($logoPath && file_exists($logoPath))
        <img src="{{ $logoPath }}" alt="{{ $agencyName }}">
    @else
        <div class="nom-agence" style="color: {{ $agencyColor }};">{{ mb_strtoupper($agencyName) }}</div>
    @endif
</div>

<div class="cadre">
    <table class="entete">
        <tr>
            <td style="width:34%; padding-top:2px;">@if($montrerEtat)<span class="tampon {{ $etatClasse }}">{{ $etatLibelle }}</span>@endif</td>
            <td>
                <div class="titre">FACTURE N° {{ $facture->numero }}</div>
                <div class="dates">
                    DATE : {{ $dateFacture }}
                    @if($echeance)<br>ÉCHÉANCE : {{ $echeance }}@endif
                </div>
            </td>
        </tr>
    </table>

    <table class="parties">
        <tr>
            <td class="agence">
                <b>{{ mb_strtoupper($agencyName) }}</b><br>
                @if($agencyAddress){{ $agencyAddress }}<br>@endif
                @if($agencyPhone)Téléphone : {{ $agencyPhone }}<br>@endif
                @if($agencyEmail){{ $agencyEmail }}<br>@endif
                @if($agencyLegal){{ $agencyLegal }}@endif
            </td>
            <td class="client">
                À : &nbsp;{{ $clientNom }}<br>
                @if($clientAdr)ADRESSE : &nbsp;{{ mb_strtoupper($clientAdr) }}<br>@endif
                @if($client?->telephone)Téléphone : {{ $client->telephone }}<br>@endif
                @if($codeClient)Code client : {{ $codeClient }}@endif
            </td>
        </tr>
    </table>

    <table class="lignes">
        <tr>
            <th style="width:{{ $avecTva ? 14 : 15 }}%">Référence</th>
            <th>Description</th>
            <th style="width:{{ $avecTva ? 12 : 13 }}%">Pu</th>
            <th style="width:{{ $avecTva ? 9 : 10 }}%">Quantité</th>
            <th style="width:{{ $avecTva ? 14 : 17 }}%">Montant</th>
            @if($avecTva)<th style="width:11%">TVA</th>@endif
        </tr>
        @foreach($lignes as $k => $l)
        <tr>
            <td class="ref">{!! nl2br(e($l['ref'] ?? '')) !!}</td>
            <td class="desc {{ $l['gras'] ? 'gras' : '' }}" style="{{ $k > 0 && $lignes[$k - 1]['sous'] ? 'padding-top:10px;' : '' }}">
                {{ $l['texte'] }}
                @if($l['sous'])<br><span class="sous">{{ $l['sous'] }}</span>@endif
            </td>
            <td class="prix">{{ $l['pu'] !== null ? $fmt($l['pu']) : '' }}</td>
            <td class="prix c">{{ $l['qte'] ?? '' }}</td>
            <td class="prix">{{ $l['montant'] !== null ? $fmt($l['montant']) : '' }}</td>
            @if($avecTva)<td class="prix">{{ $l['tva'] !== null && $l['tva'] > 0 ? $fmt($l['tva']) : '' }}</td>@endif
        </tr>
        @endforeach
        <tr class="fin">@for($c = 0; $c < $nbCol; $c++)<td></td>@endfor</tr>

        {{-- Totaux --}}
        @if($avecTva)
            <tr><td colspan="2" class="vide"></td><td colspan="2" class="case" style="border-top:none">Total hors TVA</td><td colspan="2" class="somme" style="border-top:none">{{ $fmt($horsTva) }}</td></tr>
            <tr><td colspan="2" class="vide"></td><td colspan="2" class="case">TVA{{ $facture->tva_taux ? ' ' . \App\Support\Tva::libelle($facture->tva_taux) : '' }} sur les frais de service</td><td colspan="2" class="somme petit">{{ $fmt($tva) }}</td></tr>
            <tr><td colspan="2" class="vide"></td><td colspan="2" class="case">Total TTC</td><td colspan="2" class="somme">{{ $fmt($total) }}</td></tr>
        @else
            <tr><td colspan="3" class="vide"></td><td class="case" style="border-top:none">TOTAL</td><td class="somme" style="border-top:none">{{ $fmt($total) }}</td></tr>
        @endif

        <tr><td colspan="{{ $nbCol }}" class="arrete">Arrêtée la présente facture à la somme de : {{ $lettres }}</td></tr>

        @php $sommeSpan = $avecTva ? 2 : 1; @endphp
        @if($paid > 0.5)
            <tr><td colspan="2" class="vide"></td><td colspan="2" class="case" style="font-weight:normal">Déjà versé</td><td colspan="{{ $sommeSpan }}" class="somme petit">{{ $fmt($paid) }}</td></tr>
            <tr><td colspan="2" class="vide"></td><td colspan="2" class="case">Reste à payer</td><td colspan="{{ $sommeSpan }}" class="somme">{{ $remaining > 0.5 ? $fmt($remaining) : 'Soldée' }}</td></tr>
        @else
            <tr><td colspan="2" class="vide"></td><td colspan="2" class="case">NET À PAYER</td><td colspan="{{ $sommeSpan }}" class="somme">{{ $fmt($total) }}</td></tr>
        @endif
    </table>
</div>

{{-- Paiement en plusieurs fois --}}
@if(count($echeances) > 0)
<div class="section">Échéancier de paiement</div>
<table class="echeances">
    <tr>
        <th style="width:16%">Date</th>
        <th>Échéance</th>
        <th style="width:18%">Montant</th>
        <th style="width:18%">Reste</th>
        <th style="width:14%">État</th>
    </tr>
    @foreach($echeances as $e)
    <tr>
        <td>{{ \Carbon\Carbon::parse($e['date'])->format('d/m/Y') }}</td>
        <td>{{ $e['libelle'] ?: 'Versement ' . $loop->iteration }}</td>
        <td>{{ $fmt($e['montant']) }}</td>
        <td>{{ $e['reste'] > 0 ? $fmt($e['reste']) : '' }}</td>
        <td>{{ ['payee' => 'Payée', 'partielle' => 'Entamée', 'a_venir' => 'À venir', 'en_retard' => 'En retard'][$e['etat']] ?? '' }}</td>
    </tr>
    @endforeach
</table>
@endif

<table class="direction"><tr>
    <td></td>
    <td class="signe">La Direction
        @if($cachet)<br><img src="{{ $cachet }}" alt="Cachet et signature">@endif
    </td>
</tr></table>

</body>
</html>
