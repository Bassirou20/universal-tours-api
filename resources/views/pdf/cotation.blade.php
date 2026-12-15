<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Proposition {{ $cotation->reference ?: $cotation->titre }}</title>
@php
    // Document CLIENT : le service, son programme et son prix total. La cotation
    // (prestations, coûts, fournisseurs, gain, prix par personne, notes) reste interne.
    $agencyName = $agency->name ?? '';
    $color      = $agency->primary_color ?? '#052468';
    $fmt        = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $date       = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : null;
    $client     = $cotation->client;
    $clientName = $client ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) : null;
    $pluriel    = fn (int $n, string $un, string $plusieurs) => $n . ' ' . ($n > 1 ? $plusieurs : $un);

    // « 6 adultes dont 1 en chambre individuelle, 2 enfants » ; les gratuités comptent comme
    // des adultes (le client ne voit pas qui voyage sans payer)
    $A = (int) $calcul['pax_payants'] + (int) $calcul['gratuites']; $E = (int) $calcul['enfants']; $I = (int) $calcul['individuelles'];
    $voyageurs = $E === 0 && $I === 0
        ? $pluriel((int) $calcul['voyageurs'], 'voyageur', 'voyageurs')
        : $pluriel($A, 'adulte', 'adultes') . ($I > 0 ? ' dont ' . $I . ' en chambre individuelle' : '') . ($E > 0 ? ', ' . $pluriel($E, 'enfant', 'enfants') : '');

    $debut = $cotation->date_debut ? \Carbon\Carbon::parse($cotation->date_debut) : null;
    $fin   = $cotation->date_fin ? \Carbon\Carbon::parse($cotation->date_fin) : null;
    $duree = $debut && $fin && $fin->gte($debut)
        ? $pluriel((int) $debut->diffInDays($fin) + 1, 'jour', 'jours') . ', ' . $pluriel((int) $debut->diffInDays($fin), 'nuit', 'nuits')
        : null;

    $programme = collect((array) $cotation->programme)->values();
    // Une ligne saisie = un point de la liste (les puces tapées à la main sont retirées)
    $inclus = collect(preg_split('/\R/u', (string) $cotation->inclus))->map(fn ($l) => trim(preg_replace('/^\s*[-*•–]\s*/u', '', $l)))->filter()->values();
    $formules = $calcul['formules'] ?? [];
@endphp
<style>
    @page { margin: 26px 34px 62px 34px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; line-height: 1.45; }
    .hdr { width: 100%; border-collapse: collapse; }
    .hdr td { vertical-align: middle; }
    .logo img { max-width: 150px; max-height: 52px; }
    .brand { font-size: 15px; font-weight: bold; letter-spacing: 1px; }
    .co { text-align: right; font-size: 9.5px; color: #555; line-height: 1.5; }
    .co-name { display: block; font-size: 13px; font-weight: bold; margin-bottom: 2px; }
    .bar { height: 3px; margin: 12px 0 14px; }
    .photo { text-align: center; margin: 0 0 14px; }
    .photo img { max-width: 100%; max-height: 300px; border-radius: 6px; }
    .kicker { font-size: 8.5px; font-weight: bold; letter-spacing: 1.6px; text-transform: uppercase; }
    h1 { font-size: 21px; margin: 3px 0 2px; color: #0f172a; line-height: 1.2; }
    .sous { color: #475569; font-size: 10.5px; }
    .meta { color: #6b7280; font-size: 9px; margin-top: 4px; }
    .infos { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 14px -8px 4px; }
    .infos td { vertical-align: top; width: 33%; }
    .box { border: 1px solid #e5e7eb; border-radius: 5px; padding: 8px 10px; }
    .label { font-size: 8px; text-transform: uppercase; letter-spacing: .7px; color: #6b7280; margin-bottom: 3px; }
    h2 { font-size: 12px; margin: 18px 0 8px; padding-bottom: 4px; border-bottom: 2px solid #e5e7eb; }
    .jours { width: 100%; border-collapse: collapse; }
    .jours td { vertical-align: top; padding: 0 0 9px; }
    .num { width: 34px; }
    .pastille { width: 26px; height: 18px; padding-top: 8px; border-radius: 13px; color: #fff; text-align: center; font-weight: bold; font-size: 9.5px; line-height: 1; }
    .ensemble { page-break-inside: avoid; }
    .jour-titre { font-weight: bold; font-size: 10.5px; }
    .jour-date { color: #6b7280; font-size: 9px; font-weight: normal; }
    .jour-texte { color: #374151; margin-top: 1px; }
    ul { margin: 0 0 0 14px; padding: 0; }
    li { margin: 1px 0; }
    .prix { width: 100%; border-collapse: collapse; }
    .prix td { padding: 10px 12px; vertical-align: middle; }
    .prix .nom { font-weight: bold; font-size: 11px; }
    .prix .qui { color: #6b7280; font-size: 9px; }
    .prix .montant { text-align: right; font-size: 17px; font-weight: bold; white-space: nowrap; }
    .prix .eur { text-align: right; color: #6b7280; font-size: 9px; }
    .note { margin-top: 14px; font-size: 9px; color: #555; background: #f8fafc; border-left: 3px solid #cbd5e1; padding: 7px 9px; }
    .sig { margin-top: 22px; text-align: right; font-size: 10px; }
    .muted { color: #6b7280; }
    .footer { position: fixed; bottom: -46px; left: 0; right: 0; font-size: 8.5px; color: #fff; padding: 7px 10px; }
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
        </td>
    </tr>
</table>
<div class="bar" style="background: {{ $color }};"></div>

@if(!empty($photoPath))
<div class="photo"><img src="{{ $photoPath }}" alt=""></div>
@endif

<div class="kicker" style="color: {{ $color }};">Proposition de voyage</div>
<h1>{{ $cotation->titre }}</h1>
<div class="sous">{{ implode(' · ', array_filter([$cotation->destination, $duree, $voyageurs])) }}</div>
<div class="meta">
    {{ $cotation->reference ? 'N° ' . $cotation->reference . ', émise le ' : 'Émise le ' }}{{ now()->format('d/m/Y') }}
</div>

<table class="infos">
    <tr>
        <td>
            <div class="box">
                <div class="label">Pour</div>
                <strong>{{ $clientName ?: '—' }}</strong>
                @if($client?->telephone)<br>{{ $client->telephone }}@endif
                @if($client?->email)<br>{{ $client->email }}@endif
            </div>
        </td>
        <td>
            <div class="box">
                <div class="label">Dates</div>
                @if($debut)
                    <strong>{{ $date($debut) }}</strong>@if($fin) au <strong>{{ $date($fin) }}</strong>@endif
                    @if($duree)<br><span class="muted">{{ $duree }}</span>@endif
                @else
                    <span class="muted">À définir ensemble</span>
                @endif
            </div>
        </td>
        <td>
            <div class="box">
                <div class="label">Voyageurs</div>
                <strong>{{ $voyageurs }}</strong>
                @if($cotation->valide_jusqu_au)<br><span class="muted">Prix valable jusqu'au {{ $date($cotation->valide_jusqu_au) }}</span>@endif
            </div>
        </td>
    </tr>
</table>

@if($programme->isNotEmpty())
<h2 style="border-color: {{ $color }};">Programme jour par jour</h2>
<table class="jours">
    @foreach($programme as $i => $j)
    <tr>
        <td class="num"><div class="pastille" style="background: {{ $color }};">J{{ $i + 1 }}</div></td>
        <td>
            <div class="jour-titre">
                {{ trim((string) ($j['titre'] ?? '')) ?: 'Jour ' . ($i + 1) }}
                @if($debut)<span class="jour-date"> &nbsp;{{ ucfirst($debut->copy()->addDays($i)->locale('fr')->isoFormat('dddd D MMMM')) }}</span>@endif
            </div>
            @if(trim((string) ($j['texte'] ?? '')) !== '')
            <div class="jour-texte">{!! nl2br(e(trim($j['texte']))) !!}</div>
            @endif
        </td>
    </tr>
    @endforeach
</table>
@endif

@if($inclus->isNotEmpty())
<h2 style="border-color: {{ $color }};">Ce qui est inclus</h2>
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

{{-- Le titre ne reste pas seul en bas de page : il passe avec les prix --}}
<div class="ensemble">
<h2 style="border-color: {{ $color }};">{{ count($formules) > 1 ? 'Nos formules' : 'Tarif' }}</h2>
<table class="prix">
    @if(count($formules) > 1)
        @foreach($formules as $k => $f)
        <tr style="background: {{ $k % 2 === 0 ? '#f8fafc' : '#ffffff' }};">
            <td>
                <div class="nom">{{ $f['nom'] ?: 'Formule ' . ($k + 1) }}</div>
                <div class="qui">Prix total pour {{ $voyageurs }}</div>
            </td>
            <td>
                <div class="montant" style="color: {{ $color }};">{{ $fmt($f['prix_total']) }} FCFA</div>
                @if($f['prix_total_eur'] > 0)<div class="eur">soit environ {{ number_format($f['prix_total_eur'], 2, ',', ' ') }} EUR</div>@endif
            </td>
        </tr>
        @endforeach
    @else
        <tr style="background: #f8fafc;">
            <td>
                <div class="nom">Prix total du service</div>
                <div class="qui">Pour {{ $voyageurs }}</div>
            </td>
            <td>
                <div class="montant" style="color: {{ $color }};">{{ $fmt($calcul['prix_total']) }} FCFA</div>
                @if($calcul['prix_total_eur'] > 0)<div class="eur">soit environ {{ number_format($calcul['prix_total_eur'], 2, ',', ' ') }} EUR</div>@endif
            </td>
        </tr>
    @endif
</table>
</div>

@if($cotation->conditions)
<h2 style="border-color: {{ $color }};">Conditions</h2>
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
    {{ $agencyName }}@if(!empty($agency?->phone)) – {{ $agency->phone }}@endif @if(!empty($agency?->email_contact)) – {{ $agency->email_contact }}@endif
    @if(!empty($agency?->legal_mentions))<br>{{ $agency->legal_mentions }}@endif
    <span style="float:right;">{{ $cotation->reference ?: $cotation->titre }}</span>
</div>

</body>
</html>
