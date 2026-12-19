<x-mail::message>
# Bonjour{{ $user->prenom ? ' ' . $user->prenom : '' }},

{!! \Illuminate\Support\Str::inlineMarkdown($fait, ['html_input' => 'escape']) !!}

**C'était vous ?** Vous n'avez rien à faire.

<x-mail::panel>
**Ce n'était pas vous ?** {{ $sinon }}
</x-mail::panel>

<x-mail::button :url="$url">
Ouvrir mon profil
</x-mail::button>

<x-mail::signature />
</x-mail::message>
