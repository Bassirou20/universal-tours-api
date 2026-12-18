@props(['agence'])
<tr>
<td class="header">
@if(! empty($agence['logo']))
<img src="{{ $agence['logo'] }}" alt="{{ ! empty($agence['logo_hironda']) ? 'Hironda' : $agence['nom'] }}" style="max-height: 70px; max-width: 220px; height: auto; border: none;">
@if(! empty($agence['logo_hironda']))
<br><span class="entete-agence">{{ $agence['nom'] }}</span>
@endif
@else
<span class="entete-agence">{{ $agence['nom'] }}</span>
@endif
</td>
</tr>
