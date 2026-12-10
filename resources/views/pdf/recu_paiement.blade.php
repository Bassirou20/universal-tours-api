<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Reçu de paiement</title>
@php
    $agencyName = $agency->name ?? '';
    $color      = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($agency->primary_color ?? '')) ? $agency->primary_color : '#052468';
    $fmt        = fn ($n) => number_format((float) $n, 0, ',', ' ') . ' FCFA';
    $rendu      = (float) $paiement->montant < 0;
    $numero     = 'REC-' . str_pad((string) $paiement->id, 6, '0', STR_PAD_LEFT);
@endphp
<style>
    @page { margin: 28px 34px 50px 34px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; }
    .hdr { width: 100%; border-collapse: collapse; }
    .hdr td { vertical-align: middle; }
    .logo img { max-width: 150px; max-height: 50px; }
    .co { text-align: right; font-size: 9.5px; color: #555; line-height: 1.5; }
    .bar { height: 2px; margin: 12px 0 16px; }
    h1 { font-size: 16px; margin: 0; }
    .meta { color: #6b7280; font-size: 9.5px; margin-top: 3px; }
    .grid { width: 100%; border-collapse: collapse; margin-top: 16px; }
    .grid td { padding: 7px 4px; border-bottom: 1px solid #eef0f3; }
    .grid .k { color: #6b7280; width: 45%; }
    .grid .v { text-align: right; }
    .grid .fort td { font-weight: bold; border-bottom: none; border-top: 1px solid #9ca3af; }
    .amount { margin-top: 16px; padding: 12px; text-align: center; border: 1px solid #d1d5db; }
    .amount .big { font-size: 21px; font-weight: bold; }
</style>
</head>
<body>
<table class="hdr">
    <tr>
        <td class="logo">
            @if($logoPath && file_exists($logoPath))
                <img src="{{ $logoPath }}" alt="{{ $agencyName }}">
            @else
                <strong style="font-size:15px; color: {{ $color }};">{{ $agencyName }}</strong>
            @endif
        </td>
        <td class="co">
            <strong style="color: {{ $color }};">{{ $agencyName }}</strong><br>
            @if(!empty($agency?->address)){{ $agency->address }}<br>@endif
            @if(!empty($agency?->phone))Tél : {{ $agency->phone }}@endif
        </td>
    </tr>
</table>
<div class="bar" style="background: {{ $color }};"></div>

<h1>{{ $rendu ? 'Reçu de remboursement' : 'Reçu de paiement' }}</h1>
<div class="meta">{{ $numero }} du {{ \Carbon\Carbon::parse($paiement->date_paiement ?? $paiement->created_at)->format('d/m/Y') }}</div>

<div class="amount"><div class="big" style="color: {{ $color }};">{{ $fmt(abs((float) $paiement->montant)) }}</div></div>

<table class="grid">
    <tr><td class="k">{{ $rendu ? 'Rendu à' : 'Reçu de' }}</td><td class="v">{{ $client ?: '—' }}</td></tr>
    <tr><td class="k">Dossier</td><td class="v">{{ $reference }}</td></tr>
    @if($facture)<tr><td class="k">Facture</td><td class="v">{{ $facture->numero }}</td></tr>@endif
    <tr><td class="k">Mode de paiement</td><td class="v">{{ $mode }}</td></tr>
    @if($paiement->reference)<tr><td class="k">Référence</td><td class="v">{{ $paiement->reference }}</td></tr>@endif
    <tr><td class="k">Montant total du dossier</td><td class="v">{{ $fmt($reglement['total']) }}</td></tr>
    <tr><td class="k">Total réglé à ce jour</td><td class="v">{{ $fmt($reglement['paye']) }}</td></tr>
    <tr class="fort"><td>Reste à régler</td><td class="v">{{ $fmt($reglement['reste']) }}</td></tr>
</table>

{{-- Cachet de l'agence, seulement s'il est enregistré --}}
@php $cachet = ($agency ?? null)?->cachetFilePath(); @endphp
@if($cachet)
<div style="margin-top: 18px; text-align: right; font-size: 10px; color: #555;">
    Pour {{ $agencyName }}<br>
    <img src="{{ $cachet }}" alt="Cachet et signature" style="max-width:150px; max-height:80px; margin-top:4px;">
</div>
@endif
</body>
</html>
