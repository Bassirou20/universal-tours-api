{{-- Compte de résultat, un mois ou une année. Interne à l'agence. Données : App\Services\CompteResultat. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>{{ $titre }}</title>
@php
    $nom = $agency->name ?? '';
    $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($agency->primary_color ?? '')) ? $agency->primary_color : '#052468';
    $n = count($entetes);
    $large = $n > 4;
    // Treize colonnes tiennent sur une page en largeur
    $taille = $n > 10 ? 7.2 : ($large ? 8 : 10.5);
    $f = fn ($v) => abs($v) < 0.5 ? '-' : number_format($v, 0, ',', ' ');
@endphp
<style>
    @page { margin: 26px {{ $large ? 24 : 40 }}px 46px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: {{ $taille }}px; color: #1f2937; line-height: 1.35; }
    table { border-collapse: collapse; width: 100%; }
    .hdr td { vertical-align: middle; }
    .hdr img { max-width: 150px; max-height: 46px; }
    .co { text-align: right; font-size: 9px; color: #4b5563; line-height: 1.5; }
    .co b { font-size: 12px; color: {{ $color }}; }
    h1 { font-size: 17px; color: {{ $color }}; margin: 16px 0 2px; }
    .sous { font-size: 9px; color: #4b5563; margin-bottom: 10px; }
    .r th { background: {{ $color }}; color: #fff; text-align: right; padding: {{ $large ? '6px 3px' : '8px 10px' }}; font-size: {{ $taille }}px; }
    .r td { padding: {{ $large ? '4px 3px' : '6px 10px' }}; text-align: right; white-space: nowrap; }
    .r .lib { text-align: left; white-space: normal; width: {{ $large ? '19%' : '52%' }}; }
    .section td { font-weight: bold; color: {{ $color }}; padding-top: {{ $large ? 8 : 12 }}px; }
    .ligne td { border-bottom: 1px solid #eef0f4; }
    .total td { font-weight: bold; border-top: 1px solid #9ca3af; }
    .resultat td { font-weight: bold; background: #e9eefb; border-top: 1px solid {{ $color }}; }
    .der { font-weight: bold; }
    .notes { margin-top: 14px; font-size: 8.5px; color: #4b5563; line-height: 1.5; }
    .pied { position: fixed; bottom: -30px; left: 0; right: 0; font-size: 8px; color: #6b7280; }
</style>
</head>
<body>
<div class="pied">{{ $nom }}, {{ mb_strtolower(mb_substr($titre, 0, 1)) . mb_substr($titre, 1) }}. Document interne à l'agence.</div>
<table class="hdr"><tr>
    <td>@if($logoPath && file_exists($logoPath))<img src="{{ $logoPath }}" alt="">@endif</td>
    <td class="co"><b>{{ $nom }}</b>@if(!empty($agency?->address))<br>{{ $agency->address }}@endif @if(!empty($agency?->phone))<br>Tél : {{ $agency->phone }}@endif</td>
</tr></table>
<h1>{{ $titre }}</h1>
<div class="sous">Montants en {{ $agency?->currency ?: 'XOF' }}. Établi le {{ now()->format('d/m/Y') }}.</div>
<table class="r">
    <thead><tr><th class="lib"></th>@foreach($entetes as $e)<th>{{ $e }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach($lignes as $l)
        <tr class="{{ $l['genre'] }}">
            <td class="lib">{{ $l['label'] }}</td>
            @if($l['genre'] === 'section')
                <td colspan="{{ $n }}"></td>
            @else
                @foreach($l['valeurs'] as $k => $v)<td class="{{ $total && $k === $n - 1 ? 'der' : '' }}">{{ $f($v) }}</td>@endforeach
            @endif
        </tr>
    @endforeach
    </tbody>
</table>
<div class="notes">@foreach($notes as $note)<div>{{ $note }}</div>@endforeach</div>
</body>
</html>
