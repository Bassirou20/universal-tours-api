{{-- Bon d'échange remis au voyageur ou au prestataire. Données : App\Services\Carnet. Jamais de prix. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Bon d'échange {{ $b['numero'] }}</title>
@php
    $nom   = $agency->name ?? '';
    $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($agency->primary_color ?? '')) ? $agency->primary_color : '#052468';
    $s     = $b['service'];
    $jour  = fn ($d) => $d ? ucfirst(\Carbon\Carbon::parse($d)->locale('fr')->isoFormat('dddd D MMMM YYYY')) : null;
    $noms  = $b['voyageurs'];
    $trop  = count($noms) > 40;
    $colonnes = $noms ? array_chunk($noms, (int) ceil(count($noms) / (count($noms) > 8 ? 2 : 1))) : [];
    $cachet = $agency?->cachetFilePath();
    $infos = array_filter([
        'Du' => $s['fin'] ? $jour($s['debut']) : null,
        'Au' => $s['fin'] ? $jour($s['fin']) : null,
        'Date' => $s['fin'] ? null : $jour($s['debut']),
        'Heure' => $s['heure'],
        'Lieu' => $s['lieu'] ? ucfirst($s['lieu']) : null,
        'Détail' => $s['detail'] ? ucfirst($s['detail']) : null,
    ]);
@endphp
<style>
    @page { margin: 30px 38px 58px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; line-height: 1.45; }
    table { border-collapse: collapse; width: 100%; }
    td { vertical-align: top; padding: 0; }
    .logo img { max-width: 150px; max-height: 52px; }
    .co { text-align: right; font-size: 9.5px; color: #555; line-height: 1.5; }
    .co-name { display: block; font-size: 13px; font-weight: bold; }
    .bar { height: 3px; margin: 12px 0 16px; }
    h1 { font-size: 22px; margin: 0; line-height: 1.15; }
    .num { text-align: right; font-size: 13px; font-weight: bold; }
    .muted { color: #6b7280; font-size: 9px; }
    .label { font-size: 8px; text-transform: uppercase; letter-spacing: .7px; color: #6b7280; margin-bottom: 3px; }
    .box { border: 1px solid #e5e7eb; border-radius: 5px; padding: 9px 11px; }
    .fort { font-size: 12.5px; font-weight: bold; }
    .service { border: 1.5px solid; border-radius: 6px; padding: 12px 14px; margin: 14px 0; }
    .service .titre { font-size: 15px; font-weight: bold; margin: 1px 0 8px; }
    .service td { padding: 3px 0; }
    .service .k { width: 74px; color: #6b7280; }
    .conf { margin-top: 10px; padding: 8px 11px; background: #f3f6fb; border-radius: 5px; font-size: 12px; }
    .note { margin-top: 14px; font-size: 9px; color: #555; background: #f8fafc; border-left: 3px solid #cbd5e1; padding: 7px 9px; }
    .sig { margin-top: 18px; text-align: right; }
    .footer { position: fixed; bottom: -42px; left: 0; right: 0; font-size: 8.5px; color: #fff; padding: 7px 10px; }
</style>
</head>
<body>
<table>
    <tr>
        <td class="logo">@if($logoPath && file_exists($logoPath))<img src="{{ $logoPath }}" alt="{{ $nom }}">@endif</td>
        <td class="co">
            <span class="co-name" style="color: {{ $color }};">{{ mb_strtoupper($nom) }}</span>
            @if(!empty($agency?->address)){{ $agency->address }}<br>@endif
            @if(!empty($agency?->phone))Tél : {{ $agency->phone }}@endif
            @if(!empty($agency?->email_contact))<br>{{ $agency->email_contact }}@endif
        </td>
    </tr>
</table>
<div class="bar" style="background: {{ $color }};"></div>

<table>
    <tr>
        <td><h1 style="color: {{ $color }};">Bon d'échange</h1><div class="muted">À présenter au prestataire</div></td>
        <td class="num">N° {{ $b['numero'] }}<div class="muted" style="font-weight: normal;">Émis le {{ $b['emis_le']->format('d/m/Y') }}</div></td>
    </tr>
</table>

<table style="margin-top: 14px;">
    <tr>
        @if($b['prestataire'])
        <td style="width: 49%;"><div class="box"><div class="label">Prestataire</div><div class="fort">{{ $b['prestataire'] }}</div></div></td>
        <td style="width: 2%;"></td>
        @endif
        <td><div class="box"><div class="label">{{ $b['personnes'] !== null && count($noms) !== 1 ? 'Groupe' : 'Client' }}</div><div class="fort">{{ $b['client'] }}</div>
            @if($b['personnes'])<div class="muted">{{ $b['personnes'] }} {{ $b['personnes'] > 1 ? 'personnes' : 'personne' }}</div>@endif</div></td>
    </tr>
</table>

<div class="service" style="border-color: {{ $color }};">
    <div class="label">{{ $s['categorie'] }}</div>
    <div class="titre">{{ $s['titre'] }}</div>
    <table>
        @foreach($infos as $k => $v)<tr><td class="k">{{ $k }}</td><td>{{ $v }}</td></tr>@endforeach
    </table>
    @if($s['numero'])<div class="conf">Numéro de confirmation : <strong>{{ $s['numero'] }}</strong></div>@endif
</div>

@if($noms && ! $trop)
<div class="box">
    <div class="label">{{ count($noms) > 1 ? 'Voyageurs' : 'Voyageur' }}</div>
    <table><tr>@foreach($colonnes as $c)<td>@foreach($c as $n)<div>{{ $n }}</div>@endforeach</td>@endforeach</tr></table>
    @if($b['personnes'] && $b['personnes'] > count($noms))<div class="muted">et {{ $b['personnes'] - count($noms) }} {{ $b['personnes'] - count($noms) > 1 ? 'autres personnes' : 'autre personne' }}</div>@endif
</div>
@elseif($trop)
<div class="box">Les noms sont sur la liste des participants remise avec ce bon.</div>
@endif

@if($b['remarques'])
<div style="margin-top: 14px;"><div class="label">Remarques</div>{!! nl2br(e($b['remarques'])) !!}</div>
@endif

<div class="note">
    Prestation réservée par {{ $nom }}. Les dépenses personnelles et les suppléments demandés sur place restent à la charge des voyageurs.
    @if(!empty($agency?->phone))En cas de difficulté, appelez l'agence au {{ $agency->phone }}.@endif
</div>

<div class="sig"><strong>{{ $nom }}</strong><br>
@if($cachet)<img src="{{ $cachet }}" alt="Cachet de l'agence" style="max-width: 140px; max-height: 96px; margin-top: 4px;">
@else<span style="color: #888; font-size: 9px;">Cachet et signature</span><div style="height: 60px;"></div>@endif
</div>

<div class="footer" style="background: {{ $color }};">
    {{ $nom }}@if(!empty($agency?->phone)) – {{ $agency->phone }}@endif @if(!empty($agency?->email_contact)) – {{ $agency->email_contact }}@endif
    @if(!empty($agency?->legal_mentions))<br>{{ $agency->legal_mentions }}@endif
</div>
</body>
</html>
