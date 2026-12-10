@props(['url'])
@php($brandUrl = rtrim(config('app.frontend_url', env('APP_FRONTEND_URL', $url)), '/'))
<tr>
<td class="header">
<a href="{{ $brandUrl }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') }}/email/hironda-logo.png"
     alt="{{ config('app.name', 'Hironda') }}"
     width="160"
     style="width: 160px; max-width: 160px; height: auto; border: none;">
</a>
</td>
</tr>
