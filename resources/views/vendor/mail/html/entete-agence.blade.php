@props(['agence'])
<tr>
<td class="header">
@if(! empty($agence['logo']))
<img src="{{ $agence['logo'] }}" alt="{{ $agence['nom'] }}" style="max-height: 70px; max-width: 220px; height: auto; border: none;">
@else
<span class="entete-agence">{{ $agence['nom'] }}</span>
@endif
</td>
</tr>
