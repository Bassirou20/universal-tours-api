@props(['agence'])
{{-- Signature d'une agence dans ses e-mails à ses clients (sans retrait : le texte passe ensuite par Markdown) --}}
<table class="signature" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="signature-texte" valign="top">
<span class="signature-nom">{{ $agence['nom'] }}</span><br>
@if(! empty($agence['telephone']))
Tél. <a href="tel:{{ preg_replace('/[^\d+]/', '', $agence['telephone']) }}">{{ $agence['telephone'] }}</a><br>
@endif
@if(! empty($agence['email']))
<a href="mailto:{{ $agence['email'] }}">{{ $agence['email'] }}</a><br>
@endif
@if(! empty($agence['adresse']))
{{ $agence['adresse'] }}
@endif
</td>
</tr>
</table>
