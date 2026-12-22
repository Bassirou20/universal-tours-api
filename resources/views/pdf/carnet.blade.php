{{-- Carnet de voyage du client. Données : App\Services\Carnet. Jamais de prix, de coût ni de passeport. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Carnet de voyage {{ $k['reference'] }}</title>
@php
    $nom   = $agency->name ?? '';
    $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($agency->primary_color ?? '')) ? $agency->primary_color : '#052468';
    $c     = fn ($d) => \Carbon\Carbon::parse($d)->locale('fr');
    $jour  = fn ($d) => $d ? ucfirst($c($d)->isoFormat('dddd D MMMM YYYY')) : null;
    $court = fn ($d) => $d ? ucfirst($c($d)->isoFormat('ddd D MMM')) : null;
    $dates = $k['debut'] ? ($k['fin'] && $k['fin'] !== $k['debut'] ? 'Du ' . $c($k['debut'])->isoFormat('D MMMM YYYY') . ' au ' . $c($k['fin'])->isoFormat('D MMMM YYYY') : 'Le ' . $c($k['debut'])->isoFormat('D MMMM YYYY')) : null;
    $etapes = $k['etapes'];
    $destinations = implode(', ', array_unique(array_filter(array_column($etapes, 'destination'))));
    // Dans le carnet d'un dossier, chaque voyage est nommé
    $plusieurs = count($etapes) > 1 || ($etapes && $etapes[0]['titre'] !== $k['titre']);
    $noms  = $k['voyageurs'];
    $cols  = $noms ? array_chunk($noms, (int) ceil(count($noms) / (count($noms) > 6 ? 3 : (count($noms) > 3 ? 2 : 1)))) : [];
@endphp
<style>
    @page { margin: 30px 38px 58px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; line-height: 1.45; }
    table { border-collapse: collapse; width: 100%; }
    td { vertical-align: top; padding: 0; }
    .logo img { max-width: 150px; max-height: 52px; }
    .co { text-align: right; font-size: 9.5px; color: #555; line-height: 1.5; }
    .co-name { display: block; font-size: 13px; font-weight: bold; }
    .tete { color: #fff; padding: 20px 22px; border-radius: 8px; margin: 14px 0 12px; }
    .kicker { font-size: 8.5px; font-weight: bold; letter-spacing: 1.6px; text-transform: uppercase; }
    h1 { font-size: 23px; margin: 4px 0 4px; line-height: 1.2; }
    .sous { font-size: 11px; }
    h2 { font-size: 13px; margin: 20px 0 8px; padding-bottom: 4px; border-bottom: 2px solid; }
    .etape { font-size: 11.5px; font-weight: bold; margin: 12px 0 6px; }
    .box { border: 1px solid #e5e7eb; border-radius: 5px; padding: 9px 11px; }
    .label { font-size: 8px; text-transform: uppercase; letter-spacing: .7px; color: #6b7280; margin-bottom: 3px; }
    .muted { color: #6b7280; font-size: 9px; }
    .rdv { background: #f3f6fb; border-left: 3px solid; padding: 9px 12px; margin: 12px 0 6px; page-break-inside: avoid; }
    .rdv strong { font-size: 11.5px; }
    .jours td { padding: 0 0 10px; }
    .jours tr { page-break-inside: avoid; }
    .pastille { width: 28px; height: 19px; padding-top: 9px; border-radius: 14px; color: #fff; text-align: center; font-weight: bold; font-size: 9.5px; line-height: 1; }
    .j-titre { font-weight: bold; font-size: 11px; }
    .j-photos { margin-top: 5px; }
    .j-photos img { width: 118px; margin-right: 5px; vertical-align: top; }
    .j-date { color: #6b7280; font-size: 9px; }
    .res td { border-bottom: 1px solid #e5e7eb; padding: 8px 8px 8px 0; }
    .res tr { page-break-inside: avoid; }
    .res .quand { width: 92px; font-size: 9.5px; color: #374151; }
    .res .titre { font-weight: bold; font-size: 11px; }
    .res .conf { width: 130px; text-align: right; padding-right: 0; }
    .res .conf strong { font-size: 11px; }
    ul { margin: 0 0 0 14px; padding: 0; }
    .bloc { page-break-inside: avoid; }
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

<div class="tete" style="background: {{ $color }};">
    <div class="kicker">Carnet de voyage</div>
    <h1>{{ $k['titre'] }}</h1>
    <div class="sous">{{ implode(', ', array_filter([$destinations, $dates ? ($destinations ? mb_strtolower(mb_substr($dates, 0, 1)) . mb_substr($dates, 1) : $dates) : null])) }}</div>
</div>

<div class="box">
    <div class="label">{{ count($noms) > 1 ? 'Voyageurs' : 'Voyageur' }}</div>
    <table><tr>@foreach($cols as $col)<td>@foreach($col as $n)<div><strong>{{ $n }}</strong></div>@endforeach</td>@endforeach</tr></table>
    <div class="muted" style="margin-top: 4px;">Référence {{ $k['reference'] }}, édité le {{ now()->format('d/m/Y') }}</div>
</div>

@foreach($etapes as $e)
    @if($e['rendez_vous'] || $e['contact'] || $plusieurs)
    <div class="rdv" style="border-color: {{ $color }};">
        @if($plusieurs)<div class="label">{{ $e['titre'] }}</div>@endif
        @if($e['debut'])<div><strong>Départ : {{ $jour($e['debut']) }}</strong></div>@endif
        @if($e['rendez_vous'])<div>Rendez-vous : {{ $e['rendez_vous'] }}</div>@endif
        @if($e['fin'])<div>Retour : {{ $jour($e['fin']) }}</div>@endif
        @if($e['contact'])<div>Contact sur place : {{ $e['contact'] }}</div>@endif
    </div>
    @endif
@endforeach

@if($k['services'])
<h2 style="border-color: {{ $color }}; color: {{ $color }};">Vos réservations</h2>
<table class="res">
    @foreach($k['services'] as $s)
    <tr>
        <td class="quand">@if($s['debut']){{ $court($s['debut']) }}@if($s['heure']) à {{ $s['heure'] }}@endif @if($s['fin'] && $s['fin'] !== $s['debut'])<br>au {{ mb_strtolower($court($s['fin'])) }}@endif @endif</td>
        <td>
            <div class="label">{{ $s['categorie'] }}</div>
            <div class="titre">{{ $s['titre'] }}</div>
            @if($s['prestataire'] && mb_strtolower($s['prestataire']) !== mb_strtolower($s['titre']))<div>{{ $s['prestataire'] }}</div>@endif
            @if($s['detail'] || $s['lieu'])<div class="muted">{{ ucfirst(implode(', ', array_filter([$s['detail'], $s['lieu']]))) }}</div>@endif
        </td>
        <td class="conf">@if($s['numero'])<div class="label">Confirmation</div><strong>{{ $s['numero'] }}</strong>@endif</td>
    </tr>
    @endforeach
</table>
@endif

@foreach($etapes as $e)
    @if($e['jours'] || $e['texte'])
    <h2 style="border-color: {{ $color }}; color: {{ $color }};">{{ $plusieurs ? 'Programme, ' . $e['titre'] : 'Votre programme' }}</h2>
    @if($e['jours'])
    <table class="jours">
        @foreach($e['jours'] as $i => $j)
        <tr>
            <td style="width: 38px;"><div class="pastille" style="background: {{ $color }};">J{{ $i + 1 }}</div></td>
            <td>
                <div class="j-date">{{ $jour($j['date']) }}</div>
                <div class="j-titre">{{ $j['titre'] ?: ($j['texte'] ? '' : 'Journée libre') }}</div>
                @if($j['texte'])<div>{!! nl2br(e($j['texte'])) !!}</div>@endif
                @if(! empty($j['photos']))
                <div class="j-photos">@foreach($j['photos'] as $src)<img src="{{ $src }}" alt="">@endforeach</div>
                @endif
            </td>
        </tr>
        @endforeach
    </table>
    @else
    <div>{!! nl2br(e(trim($e['texte']))) !!}</div>
    @endif
    @endif
@endforeach

@foreach($etapes as $e)
    @if($e['inclus'])
    <div class="bloc">
        <h2 style="border-color: {{ $color }}; color: {{ $color }};">Ce qui est inclus{{ $plusieurs ? ', ' . $e['titre'] : '' }}</h2>
        <ul>@foreach($e['inclus'] as $l)<li>{{ $l }}</li>@endforeach</ul>
    </div>
    @endif
    @if($e['infos'])
    <h2 style="border-color: {{ $color }}; color: {{ $color }};">Informations pratiques</h2>
    <div>{!! nl2br(e(trim($e['infos']))) !!}</div>
    @endif
    @if($e['conditions'])
    <h2 style="border-color: {{ $color }}; color: {{ $color }};">Conditions</h2>
    <div>{!! nl2br(e(trim($e['conditions']))) !!}</div>
    @endif
@endforeach

<div class="rdv bloc" style="border-color: {{ $color }}; margin-top: 20px;">
    <strong>Une question pendant le voyage ?</strong>
    <div>{{ implode(', ', array_filter([$nom, $agency?->phone, $agency?->email_contact])) }}</div>
</div>

<div class="footer" style="background: {{ $color }};">
    {{ $nom }}@if(!empty($agency?->phone)) – {{ $agency->phone }}@endif @if(!empty($agency?->email_contact)) – {{ $agency->email_contact }}@endif
    @if(!empty($agency?->legal_mentions))<br>{{ $agency->legal_mentions }}@endif
</div>
</body>
</html>
