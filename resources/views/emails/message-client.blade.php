<x-mail::message :agence="$expediteur">
{!! $corpsHtml !!}

@if(count($nomsPieces))
<x-mail::panel>
**{{ count($nomsPieces) > 1 ? 'Documents joints' : 'Document joint' }} :** {{ implode(', ', $nomsPieces) }}
</x-mail::panel>
@endif

<x-mail::signature-agence :agence="$expediteur" />
</x-mail::message>
