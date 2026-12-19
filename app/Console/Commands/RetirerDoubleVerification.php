<?php

namespace App\Console\Commands;

use App\Mail\AlerteSecuriteMail;
use App\Models\User;
use App\Services\DoubleVerification;
use Illuminate\Console\Command;

/** Secours : téléphone et codes perdus. Se lance sur le serveur, après avoir vérifié qui demande. */
class RetirerDoubleVerification extends Command
{
    protected $signature = 'compte:retirer-double {email : Adresse du compte}';
    protected $description = "Retire la double vérification d'un compte dont le téléphone est perdu";

    public function handle(): int
    {
        $u = User::where('email', trim((string) $this->argument('email')))->first();
        if (! $u || ! DoubleVerification::active($u)) {
            $this->error($u ? "Ce compte n'a pas de double vérification." : 'Aucun compte avec cette adresse.');

            return self::FAILURE;
        }
        DoubleVerification::retirer($u);
        AlerteSecuriteMail::double($u, false);
        $this->info('Double vérification retirée : le mot de passe suffit de nouveau. La personne est prévenue par e-mail.');

        return self::SUCCESS;
    }
}
