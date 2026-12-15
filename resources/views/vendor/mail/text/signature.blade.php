L'équipe Hironda
Logiciel de gestion pour agences de voyage
@if(config('app.contact.telephones'))
Tél. {{ config('app.contact.telephones') }}
@endif
{{ rtrim(config('app.frontend_url'), '/') }}@if(config('app.contact.email')) · {{ config('app.contact.email') }}@endif
