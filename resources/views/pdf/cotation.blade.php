<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Proposition {{ $cotation->reference ?: $cotation->titre }}</title>
@php
    // Document CLIENT : le service et son prix total. La cotation (prestations, coûts,
    // fournisseurs, gain, prix par personne, notes) reste interne à l'agence.
    $agencyName  = $agency->name ?? '';
    $color       = $agency->primary_color ?? '#052468';
    $fmt         = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $date        = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : null;
    $client      = $cotation->client;
    $clientName  = $client ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) : null;
@endphp
<style>
    @page { margin: 28px 34px 60px 34px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; }
    .hdr { width: 100%; border-collapse: collapse; }
    .hdr td { vertical-align: middle; }
    .logo img { max-width: 150px; max-height: 50px; }
    .brand { font-size: 15px; font-weight: bold; letter-spacing: 1px; }
    .co { text-align: right; font-size: 9.5px; color: #555; line-height: 1.5; }
    .co-name { display: block; font-size: 13px; font-weight: bold; margin-bottom: 2px; }
    .bar { height: 3px; margin: 12px 0 14px; }
    h1 { font-size: 17px; margin: 0; letter-spacing: .5px; }
    .meta { color: #6b7280; font-size: 9.5px; margin-top: 3px; }
    .box { border: 1px solid #e5e7eb; border-radius: 4px; padding: 9px 11px; }
    .label { font-size: 8.5px; text-transform: uppercase; letter-spacing: .6px; color: #6b7280; margin-bottom: 3px; }
    .two { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 0 -8px 12px; }
    .two td { width: 50%; vertical-align: top; }
    h2 { font-size: 11.5px; margin: 14px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #e5e7eb; }
    .cat { font-weight: bold; margin: 7px 0 2px; font-size: 10px; }
    ul { margin: 0 0 0 14px; padding: 0; }
    li { margin: 1px 0; }
    .price { width: 100%; border-collapse: collapse; margin-top: 6px; }
    .price td { padding: 6px 10px; border-bottom: 1px solid #f1f5f9; }
    .price .big { font-size: 15px; font-weight: bold; text-align: right; }
    .right { text-align: right; }
    .muted { color: #6b7280; }
    .note { margin-top: 12px; font-size: 9px; color: #555; background: #f8fafc; border-left: 3px solid #cbd5e1; padding: 7px 9px; }
    .sig { margin-top: 26px; text-align: right; font-size: 10px; }
    .footer { position: fixed; bottom: -40px; left: 0; right: 0; font-size: 8.5px; color: #fff; padding: 7px 10px; }
</style>
</head>
<body>

<table class="hdr">
    <tr>
        <td class="logo">
            @if($logoPath && file_exists($logoPath))
                <img src="{{ $logoPath }}" alt="{{ $agencyName }}">
            @else
                <div class="brand" style="color: {{ $color }};">{{ strtoupper($agencyName) }}</div>
            @endif
        </td>
        <td class="co">
            <span class="co-name" style="color: {{ $color }};">{{ strtoupper($agencyName) }}</span>
            @if(!empty($agency?->address)){{ $agency->address }}<br>@endif
            @if(!empty($agency?->phone))Tél : {{ $agency->phone }}@endif
            @if(!empty($agency?->phone) && !empty($agency?->email_contact)) &nbsp;|&nbsp; @endif
            @if(!empty($agency?->email_contact)){{ $agency->email_contact }}@endif
            @if(!empty($agency?->legal_mentions))<br>{{ $agency->legal_mentions }}@endif
        </td>
    </tr>
</table>
<div class="bar" style="background: {{ $color }};"></div>

<h1 style="color: {{ $color }};">PROPOSITION DE VOYAGE</h1>
<div class="meta">
    {{ $cotation->reference ? 'N° ' . $cotation->reference . ', émise le ' : 'Émise le ' }}{{ now()->format('d/m/Y') }}@if($cotation->valide_jusqu_au), valable jusqu'au {{ $date($cotation->valide_jusqu_au) }}@endif
</div>

<table class="two" style="margin-top: 12px;">
    <tr>
        <td>
            <div class="box">
                <div class="label">Client</div>
                <strong>{{ $clientName ?: '—' }}</strong>
                @if($client?->telephone)<br>{{ $client->telephone }}@endif
                @if($client?->email)<br>{{ $client->email }}@endif
            </div>
        </td>
        <td>
            <div class="box">
                <div class="label">Voyage</div>
                <strong>{{ $cotation->titre }}</strong>
                @if($cotation->destination)<br>{{ $cotation->destination }}@endif
                @if($cotation->date_debut)
                    <br>Du {{ $date($cotation->date_debut) }}@if($cotation->date_fin) au {{ $date($cotation->date_fin) }}@endif
                @endif
                <br>{{ $calcul['voyageurs'] }} voyageur{{ $calcul['voyageurs'] > 1 ? 's' : '' }}
            </div>
        </td>
    </tr>
</table>

@php
    // Une ligne saisie = un point de la liste (les puces tapées à la main sont retirées)
    $inclus = collect(preg_split('/\R/u', (string) $cotation->inclus))->map(fn ($l) => trim(preg_replace('/^\s*[-*•–]\s*/u', '', $l)))->filter()->values();
@endphp
@if($inclus->isNotEmpty())
<h2>Ce qui est inclus</h2>
@if($inclus->count() === 1)
<div>{{ $inclus->first() }}</div>
@else
<ul>
    @foreach($inclus as $l)
    <li>{{ $l }}</li>
    @endforeach
</ul>
@endif
@endif

<h2>Tarif</h2>
<table class="price">
    <tr>
        <td>Prix total du service</td>
        <td class="big" style="color: {{ $color }};">{{ $fmt($calcul['prix_total']) }} FCFA</td>
    </tr>
    @if($calcul['prix_total_eur'] > 0)
    <tr>
        <td class="muted">Soit environ</td>
        <td class="right muted">{{ number_format($calcul['prix_total_eur'], 2, ',', ' ') }} EUR</td>
    </tr>
    @endif
</table>

@if($cotation->conditions)
<h2>Conditions</h2>
<div>{!! nl2br(e($cotation->conditions)) !!}</div>
@endif

<div class="note">
    Cette proposition n'a pas valeur de facture. Les tarifs sont établis selon la disponibilité des prestataires
    à la date d'émission et seront confirmés à la réservation.
</div>

@php $cachet = ($agency ?? null)?->cachetFilePath(); @endphp
<div class="sig">
    <strong>La Direction – {{ $agencyName }}</strong><br>
    @if($cachet)
        <img src="{{ $cachet }}" alt="Cachet et signature" style="max-width:150px; max-height:80px; margin-top:4px;">
    @else
        <span class="muted">Signature &amp; cachet</span>
    @endif
</div>

<div class="footer" style="background: {{ $color }};">
    {{ $agencyName }}@if(!empty($agency?->legal_mentions)) – {{ $agency->legal_mentions }}@endif
    <span style="float:right;">{{ $cotation->reference ?: $cotation->titre }}</span>
</div>

</body>
</html>
