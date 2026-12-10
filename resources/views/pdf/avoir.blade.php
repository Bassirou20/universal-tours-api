<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Reçu {{ $avoir->reference ?: 'AV-' . $avoir->id }}</title>
@php
    $agencyName = $agency->name ?? '';
    $color      = $agency->primary_color ?? '#052468';
    $fmt        = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $client     = $avoir->client;
    $clientName = $client ? trim(($client->prenom ?? '') . ' ' . ($client->nom ?? '')) : '—';
    $isDepot    = $avoir->type === 'depot';
    $isRmb      = ! $isDepot && str_starts_with((string) $avoir->reference, 'AV-RMB');
    $titre      = $isDepot ? 'REÇU DE DÉPÔT' : ($isRmb ? 'REÇU DE REMBOURSEMENT' : "UTILISATION D'AVOIR");
    $date       = \Carbon\Carbon::parse($avoir->date_avoir ?? $avoir->created_at)->format('d/m/Y');
    $agent      = $avoir->user ? trim(($avoir->user->prenom ?? '') . ' ' . ($avoir->user->nom ?? '')) : null;
    // Anciens mouvements sans référence : numéro de repli stable
    $numero     = $avoir->reference ?: 'AV-' . str_pad((string) $avoir->id, 5, '0', STR_PAD_LEFT);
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
    .bar { height: 3px; margin: 12px 0 16px; }
    h1 { font-size: 17px; margin: 0; letter-spacing: .5px; }
    .meta { color: #6b7280; font-size: 9.5px; margin-top: 3px; }
    .box { border: 1px solid #e5e7eb; border-radius: 4px; padding: 10px 12px; margin-top: 14px; }
    .label { font-size: 8.5px; text-transform: uppercase; letter-spacing: .6px; color: #6b7280; margin-bottom: 3px; }
    .grid { width: 100%; border-collapse: collapse; margin-top: 14px; }
    .grid td { padding: 7px 10px; border-bottom: 1px solid #f1f5f9; }
    .grid .k { color: #6b7280; width: 45%; }
    .grid .v { text-align: right; font-weight: bold; }
    .amount { margin-top: 16px; padding: 14px; text-align: center; border-radius: 4px; }
    .amount .big { font-size: 22px; font-weight: bold; }
    .note { margin-top: 14px; font-size: 9.5px; color: #555; background: #f8fafc; border-left: 3px solid #cbd5e1; padding: 7px 9px; }
    .sig { width: 100%; margin-top: 34px; font-size: 10px; }
    .sig td { width: 50%; vertical-align: top; }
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
        </td>
    </tr>
</table>
<div class="bar" style="background: {{ $color }};"></div>

<h1 style="color: {{ $color }};">{{ $titre }}</h1>
<div class="meta">N° {{ $numero }} du {{ $date }}</div>

<div class="box">
    <div class="label">Client</div>
    <strong>{{ $clientName }}</strong>
    @if($client?->telephone)<br>Tél : {{ $client->telephone }}@endif
    @if($client?->email)<br>{{ $client->email }}@endif
</div>

<div class="amount" style="background: {{ $isDepot ? '#ecfdf5' : '#fffbeb' }}; color: {{ $isDepot ? '#047857' : '#b45309' }};">
    <div class="label" style="color: inherit;">
        {{ $isDepot ? 'Montant reçu' : ($isRmb ? 'Montant remboursé' : 'Montant utilisé') }}
    </div>
    <div class="big">{{ $fmt($avoir->montant) }} XOF</div>
</div>

<table class="grid">
    <tr><td class="k">Opération</td><td class="v">{{ $isDepot ? "Dépôt sur le compte d'avoir" : ($isRmb ? 'Remboursement au client' : 'Règlement par avoir') }}</td></tr>
    @if($avoir->facture)
        <tr><td class="k">Facture réglée</td><td class="v">{{ $avoir->facture->numero }}</td></tr>
    @endif
    <tr><td class="k">Solde d'avoir après l'opération</td><td class="v">{{ $fmt($avoir->solde_apres) }} XOF</td></tr>
    <tr><td class="k">Solde d'avoir à ce jour</td><td class="v">{{ $fmt($soldeActuel) }} XOF</td></tr>
    @if($agent)
        <tr><td class="k">Enregistré par</td><td class="v">{{ $agent }}</td></tr>
    @endif
</table>

@if($avoir->notes)
    <div class="note">{{ $avoir->notes }}</div>
@endif

@if($isDepot)
    <div class="note">Ce montant est disponible sur votre compte d'avoir et pourra être utilisé pour régler vos prochaines réservations auprès de {{ $agencyName }}.</div>
@endif

@php $cachet = ($agency ?? null)?->cachetFilePath(); @endphp
<table class="sig">
    <tr>
        <td>Signature du client</td>
        <td style="text-align: right;">Pour {{ $agencyName }}@if($cachet)<br><img src="{{ $cachet }}" alt="Cachet et signature" style="max-width:150px; max-height:80px; margin-top:4px;">@endif</td>
    </tr>
</table>

<div class="footer" style="background: {{ $color }};">
    {{ $agencyName }}@if(!empty($agency?->legal_mentions)) – {{ $agency->legal_mentions }}@endif
    <span style="float:right;">{{ $numero }}</span>
</div>

</body>
</html>
