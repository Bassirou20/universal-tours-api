{!! $expediteur['nom'] !!}

{!! $corpsTexte !!}

@if(count($nomsPieces))
{{ count($nomsPieces) > 1 ? 'Documents joints' : 'Document joint' }} : {!! implode(', ', $nomsPieces) !!}

@endif
--
{!! $expediteur['nom'] !!}
@if(! empty($expediteur['telephone']))
Tél. {!! $expediteur['telephone'] !!}
@endif
@if(! empty($expediteur['email']))
{!! $expediteur['email'] !!}
@endif

Message envoyé par {!! $expediteur['nom'] !!} avec Hironda.
