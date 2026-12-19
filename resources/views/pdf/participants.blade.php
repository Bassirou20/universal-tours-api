{{-- Liste des participants pour le prestataire (réceptif, hôtel, compagnie). Ni prix ni paiement. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Liste des participants</title>
@php
    $nom   = $agency->name ?? '';
    $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($agency->primary_color ?? '')) ? $agency->primary_color : '#052468';
    $date  = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '';
    // Les passeports n'y sont que si le voyage les demande
    $passeport = (bool) $depart->voyage?->passeport_requis;
    $manquants = max(0, $attendus - count($voyageurs));
@endphp
<style>
    @page { margin: 28px 34px 46px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1f2937; }
    .hdr { width: 100%; border-collapse: collapse; }
    .hdr td { vertical-align: middle; }
    .muted { color: #6b7280; }
    h1 { font-size: 16px; margin: 12px 0 2px; }
    .meta { margin-bottom: 10px; line-height: 1.5; color: #4b5563; }
    table.l { width: 100%; border-collapse: collapse; }
    table.l th { text-align: left; background: #f3f4f6; padding: 6px; font-size: 8.5px; border-bottom: 1px solid #d1d5db; }
    table.l td { padding: 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    table.l tr { page-break-inside: avoid; }
    .avis { margin-top: 10px; font-size: 8.5px; color: #555; }
</style>
</head>
<body>
<table class="hdr"><tr>
    <td>@if($logoPath && file_exists($logoPath))<img src="{{ $logoPath }}" style="max-width:140px;max-height:46px">@else<strong style="color: {{ $color }}">{{ $nom }}</strong>@endif</td>
    <td style="text-align:right" class="muted"><strong style="color: {{ $color }}">{{ $nom }}</strong>@if(!empty($agency?->phone))<br>{{ $agency->phone }}@endif<br>Édité le {{ now()->format('d/m/Y') }}</td>
</tr></table>
<h1 style="color: {{ $color }}">Liste des participants</h1>
<div class="meta">
    <strong>{{ $depart->voyage?->nom }}</strong>@if($depart->voyage?->destination), {{ $depart->voyage->destination }}@endif<br>
    Départ le {{ $date($depart->date_depart) }}@if($depart->date_retour), retour le {{ $date($depart->date_retour) }}@endif<br>
    {{ $attendus }} {{ $attendus > 1 ? 'participants' : 'participant' }}
</div>
<table class="l">
    <thead><tr>
        <th style="width:4%">N°</th><th>Nom</th><th>Prénom</th><th style="width:11%">Né(e) le</th><th style="width:12%">Nationalité</th>
        @if($passeport)<th style="width:13%">Passeport</th><th style="width:11%">Expire le</th>@endif
        <th style="width:24%">Remarques</th>
    </tr></thead>
    <tbody>
    @foreach($voyageurs as $n => $v)
        <tr>
            <td>{{ $n + 1 }}</td><td><strong>{{ $v['nom'] }}</strong></td><td>{{ $v['prenom'] }}</td><td>{{ $date($v['date_naissance']) }}</td><td>{{ $v['nationalite'] }}</td>
            @if($passeport)<td>{{ $v['passeport_numero'] }}</td><td>{{ $date($v['passeport_expiration']) }}</td>@endif
            <td>{{ $v['remarques'] }}</td>
        </tr>
    @endforeach
    @if($manquants)<tr><td colspan="{{ $passeport ? 8 : 6 }}" class="muted">{{ $manquants }} {{ $manquants > 1 ? 'noms à venir' : 'nom à venir' }}</td></tr>@endif
    @if(! $attendus)<tr><td colspan="{{ $passeport ? 8 : 6 }}" class="muted">Aucun inscrit pour le moment.</td></tr>@endif
    </tbody>
</table>
@if($passeport)<div class="avis">Document confidentiel : il contient des numéros de passeport. À remettre seulement au prestataire qui en a besoin.</div>@endif
</body>
</html>
