<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Liste des inscrits</title>
@php
    // Document pour le guide : noms et téléphones, sans prix ni paiement.
    $color = $agency->primary_color ?? '#052468';
    $inscriptions = $depart->inscriptions;
@endphp
<style>
    @page { margin: 28px 34px 50px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
    .hdr { width: 100%; border-collapse: collapse; }
    .hdr td { vertical-align: middle; }
    .brand { font-size: 14px; font-weight: bold; }
    h1 { font-size: 16px; margin: 12px 0 2px; }
    .meta { color: #6b7280; margin-bottom: 10px; line-height: 1.5; }
    table.l { width: 100%; border-collapse: collapse; }
    table.l th { text-align: left; background: #f3f4f6; padding: 6px; font-size: 9px; border-bottom: 1px solid #d1d5db; }
    table.l td { padding: 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .case { display: inline-block; width: 11px; height: 11px; border: 1px solid #6b7280; }
    .muted { color: #6b7280; }
</style>
</head>
<body>
<table class="hdr"><tr>
    <td>@if($logoPath && file_exists($logoPath))<img src="{{ $logoPath }}" style="max-width:140px;max-height:46px">@if(! $agency?->logo_url)<br><span class="brand" style="color: {{ $color }}">{{ $agency->name ?? '' }}</span>@endif @else<span class="brand" style="color: {{ $color }}">{{ $agency->name ?? '' }}</span>@endif</td>
    <td style="text-align:right" class="muted">Édité le {{ now()->format('d/m/Y') }}</td>
</tr></table>
<h1 style="color: {{ $color }}">{{ $depart->voyage?->nom }}</h1>
<div class="meta">
    Départ le {{ $depart->date_depart->format('d/m/Y') }}@if($depart->date_retour), retour le {{ $depart->date_retour->format('d/m/Y') }}@endif<br>
    @if($depart->rendez_vous)Rendez-vous : {{ $depart->rendez_vous }}<br>@endif
    {{ $inscriptions->sum('nb_places') }} place(s) occupée(s), {{ $inscriptions->count() }} inscription(s)
</div>
<table class="l">
    <thead><tr><th style="width:5%">Présent</th><th style="width:27%">Client</th><th style="width:16%">Téléphone</th><th style="width:22%">Personnes</th><th>Voyageurs et remarques</th></tr></thead>
    <tbody>
    @forelse($inscriptions as $i)
        <tr>
            <td><span class="case"></span></td>
            <td>{{ $i->client ? trim($i->client->prenom . ' ' . $i->client->nom) : '' }}<br><span class="muted">{{ $i->reference }}</span></td>
            <td>{{ $i->client?->telephone }}</td>
            <td>{{ $i->lignes->map(fn ($l) => $l->libelle . ' (' . $l->quantite . ')')->implode(', ') }}</td>
            <td>
                @foreach($i->voyageurs as $v)
                    <div>{{ trim($v->prenom . ' ' . $v->nom) }}@if($v->telephone) ({{ $v->telephone }})@endif @if($v->remarques)<span class="muted">{{ $v->remarques }}</span>@endif</div>
                @endforeach
            </td>
        </tr>
    @empty
        <tr><td colspan="5" class="muted">Aucun inscrit pour le moment.</td></tr>
    @endforelse
    </tbody>
</table>
</body>
</html>
