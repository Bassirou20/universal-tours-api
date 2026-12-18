{{-- Reçu sur le modèle du carnet « Avis de recette » de l'agence. Rempli par App\Support\RecuPdf. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Reçu {{ $r['numero'] }}</title>
@php
    $nom    = $agency->name ?? '';
    $c      = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($agency->primary_color ?? '')) ? $agency->primary_color : '#052468';
    $fmt    = fn ($n) => number_format((float) $n, 0, ',', '.');
    $devise = in_array(strtoupper((string) ($agency->currency ?? 'XOF')), ['', 'XOF', 'XAF'], true) ? 'Francs' : strtoupper($agency->currency);
    $lettres = \App\Support\MontantEnLettres::somme($r['montant'], $agency->currency ?? 'XOF');
    $lettres = mb_strtoupper(mb_substr($lettres, 0, 1)) . mb_substr($lettres, 1);
    $mode   = fn (string $m) => \App\Services\SuiviClient::mode($m);
    $rangees = array_chunk($r['modes'], 4);
    $long   = count($rangees) > 1;
@endphp
<style>
    @page { margin: 22px 30px 18px 30px; }
    body { margin: 0; font-family: Helvetica, Arial, sans-serif; font-size: 10.5px; color: #111; }
    table { border-collapse: collapse; width: 100%; }
    td, th { padding: 0; vertical-align: top; }
    .b { color: {{ $c }}; }
    .agence { font-size: 9.5px; line-height: 1.5; font-weight: bold; }
    .agence .nom { font-size: 15px; letter-spacing: .3px; line-height: 1.3; }
    .logo img { max-width: 150px; max-height: 52px; }
    .titre { font-size: 19px; font-weight: bold; text-align: center; margin: 2px 0 7px 0; white-space: nowrap; }
    .modes { table-layout: fixed; }
    .modes th { border: 1px solid {{ $c }}; color: {{ $c }}; font-size: 9px; padding: 3px 4px; text-align: center; }
    .modes td { border: 1px solid {{ $c }}; font-size: 11px; font-weight: bold; padding: 5px 4px; text-align: center; white-space: nowrap; }
    .modes td .ref { font-size: 7.5px; font-weight: normal; white-space: normal; }
    .pieces { font-size: 9px; line-height: 1.75; }
    .filet { border-top: 2px solid {{ $c }}; margin: 9px 0 7px 0; }
    .cadre { font-size: 16px; font-weight: bold; }
    .numero { font-size: 13px; font-weight: bold; color: #c81e1e; text-align: right; white-space: nowrap; }
    .bon { margin-top: 5px; }
    .bon td { vertical-align: middle; }
    .somme { border: 1.5px solid {{ $c }}; padding: 5px 8px; font-size: 16px; font-weight: bold; text-align: center; white-space: nowrap; }
    .l { margin-top: 13px; }
    .l td { vertical-align: bottom; }
    .l .k { color: {{ $c }}; font-weight: bold; white-space: nowrap; padding: 0 6px 4px 0; width: 1%; }
    .l .v { border-bottom: 1px dotted {{ $c }}; font-size: 12.5px; padding-bottom: 3px; }
    .l .encadre { border: 1.5px solid {{ $c }}; font-size: 12.5px; padding: 5px 8px; }
    .bas { position: relative; margin-top: 18px; }
    .signer td { width: 33.33%; text-align: center; }
    .signer .k { color: {{ $c }}; font-weight: bold; font-size: 10px; }
    .signer .v { font-size: 11.5px; padding-top: 3px; height: 17px; }
    .caisse { margin-top: 12px; table-layout: fixed; }
    .caisse th { border: 1px solid {{ $c }}; color: {{ $c }}; font-size: 10px; padding: 3px 4px; text-align: center; }
    .caisse th span { font-weight: normal; font-size: 8px; }
    .caisse td { border: 1px solid {{ $c }}; font-size: 13.5px; font-weight: bold; text-align: center; vertical-align: middle; height: 44px; white-space: nowrap; }
    /* Sur « Le caissier » et le cadre comptable, comme sur le carnet */
    .cachet { position: absolute; right: 0; top: 62px; width: 25%; text-align: center; }
    .cachet img { max-width: 138px; max-height: 100px; }
</style>
</head>
<body>

<table>
    <tr>
        <td style="width: 37%; border-right: 2px solid {{ $c }}; padding-right: 10px;">
            <div class="logo">
                @if($logoPath && file_exists($logoPath))<img src="{{ $logoPath }}" alt="{{ $nom }}">@endif
            </div>
            <div class="agence b">
                <div class="nom">{{ mb_strtoupper($nom) }}</div>
                @if(!empty($agency?->address)){{ $agency->address }}<br>@endif
                @if(!empty($agency?->phone))Tél : {{ $agency->phone }}<br>@endif
                @if(!empty($agency?->email_contact))E-mail : {{ $agency->email_contact }}@endif
            </div>
        </td>
        <td style="padding-left: 14px;">
            <div class="titre b">{{ $r['titre'] }}</div>
            <table>
                <tr>
                    @if($r['modes'])
                    <td>
                        @foreach($rangees as $rangee)
                        <table class="modes" style="{{ $loop->first ? '' : 'margin-top:-1px;' }}">
                            <tr>@foreach($rangee as $m)<th>{{ $mode($m['mode']) }}</th>@endforeach</tr>
                            <tr>@foreach($rangee as $m)<td style="{{ $long ? 'padding:3px 4px;' : '' }}">{{ $fmt($m['montant']) }}@if($m['reference'])<div class="ref">{{ $m['reference'] }}</div>@endif</td>@endforeach</tr>
                        </table>
                        @endforeach
                    </td>
                    @endif
                    <td class="pieces b" style="{{ $r['modes'] ? 'width: 36%; padding-left: 12px;' : '' }}">
                        @foreach($r['pieces'] as $k => $v)<div><b>{{ $k }} :</b> <span style="color:#111">{{ $v }}</span></div>@endforeach
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

<div class="filet"></div>

<table>
    <tr>
        <td class="cadre b">CADRE ADMINISTRATIF</td>
        <td class="numero">N° : {{ $r['numero'] }}</td>
    </tr>
</table>
<table class="bon">
    <tr>
        <td></td>
        <td class="b" style="width: 1%; white-space: nowrap; font-weight: bold; padding-right: 10px;">Bon pour {{ $devise }}</td>
        <td class="somme" style="width: 30%;"># {{ $fmt($r['montant']) }} #</td>
    </tr>
</table>

<table class="l"><tr><td class="k">{{ $r['client'][0] }} :</td><td class="v">{{ $r['client'][1] }}</td></tr></table>
<table class="l"><tr><td class="k" style="padding-bottom: 7px;">La somme de :</td><td class="encadre">{{ $lettres }}</td></tr></table>
<table class="l"><tr><td class="k">{{ $r['objet'][0] }} :</td><td class="v">{{ \Illuminate\Support\Str::limit($r['objet'][1], 170) }}</td></tr></table>

<div class="bas">
<table class="signer">
    <tr>
        <td class="k">{{ $r['a_signer'] ? 'LE CLIENT' : "L'ENCAISSEUR" }}</td>
        <td class="k">DATE</td>
        <td class="k">LE CAISSIER</td>
    </tr>
    <tr>
        <td class="v">{{ $r['a_signer'] ? '' : $r['encaisseur'] }}</td>
        <td class="v">{{ $r['date'] }}</td>
        <td class="v">{{ $r['a_signer'] ? $r['encaisseur'] : '' }}</td>
    </tr>
</table>

<table class="caisse">
    <tr>
        @foreach($r['colonnes'] as [$titre, $sous, $n])<th>{{ $titre }}<br><span>{{ $sous }}</span></th>@endforeach
        <th>Cadre comptable<br><span>&nbsp;</span></th>
    </tr>
    <tr>
        @foreach($r['colonnes'] as [$titre, $sous, $n])<td>{{ $fmt($n) }}</td>@endforeach
        <td></td>
    </tr>
</table>

@if($cachet)<div class="cachet"><img src="{{ $cachet }}" alt="Cachet de l'agence"></div>@endif
</div>

</body>
</html>
