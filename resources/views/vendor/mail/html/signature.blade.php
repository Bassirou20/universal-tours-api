{{-- Signature des e-mails de la plateforme : <x-mail::signature /> (sans retrait : le texte passe ensuite par Markdown) --}}
@php
$site = rtrim(config('app.frontend_url'), '/');
$contact = config('app.contact.email');
$whatsapp = trim((string) config('app.contact.whatsapp'));
$telephones = collect(explode('/', (string) config('app.contact.telephones')))->map(fn ($t) => trim($t))->filter()->values();
$lienTel = function (string $t) { $c = preg_replace('/\D/', '', $t); return 'tel:' . (strlen($c) === 9 ? '+221' . $c : '+' . $c); };
@endphp
<table class="signature" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="signature-logo" width="48" valign="top">
<img src="{{ rtrim(config('app.url'), '/') }}/email/hironda-oiseau.png" width="44" height="44" alt="Hironda" style="display: block; width: 44px; height: 44px; border: none; border-radius: 10px;">
</td>
<td class="signature-texte" valign="top">
<span class="signature-nom">L'équipe Hironda</span><br>
Logiciel de gestion pour agences de voyage<br>
@if($telephones->isNotEmpty())
Tél. @foreach($telephones as $t)<a href="{{ $lienTel($t) }}">{{ $t }}</a>@if(! $loop->last) / @endif @endforeach<br>
@endif
@if($whatsapp !== '')
WhatsApp <a href="https://wa.me/{{ preg_replace('/\D/', '', $whatsapp) }}">{{ $whatsapp }}</a><br>
@endif
<a href="{{ $site }}">{{ str_replace(['https://', 'http://'], '', $site) }}</a>@if($contact)<br><a href="mailto:{{ $contact }}">{{ $contact }}</a>@endif
</td>
</tr>
</table>
