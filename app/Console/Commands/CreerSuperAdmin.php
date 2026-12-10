<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Crée le compte qui pilote la plateforme (super-admin, sans agence).
 *
 * Le mot de passe est demandé au clavier, jamais en argument : il n'apparaît ni dans
 * l'historique du terminal ni dans la liste des processus. Un compte déjà rattaché à
 * une agence n'est jamais transformé : il quitterait son agence.
 */
class CreerSuperAdmin extends Command
{
    protected $signature = 'plateforme:super-admin {email : Adresse du compte} {--mot-de-passe : Changer le mot de passe d\'un super-admin existant}';
    protected $description = 'Crée le compte super-admin de la plateforme (mot de passe tapé au clavier)';

    private const LONGUEUR_MIN = 8;

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Adresse email invalide : {$email}");

            return self::FAILURE;
        }

        $existant = User::where('email', $email)->first();
        if ($existant && ! $existant->isSuperAdmin()) {
            $this->error("Ce compte existe déjà dans une agence (rôle {$existant->role}). Il n'est pas modifié : utilisez une autre adresse.");

            return self::FAILURE;
        }
        if ($existant && ! $this->option('mot-de-passe')) {
            $this->info("{$email} est déjà super-admin. Rien n'a changé (--mot-de-passe pour changer son mot de passe).");

            return self::SUCCESS;
        }
        if (! $this->input->isInteractive()) {
            $this->error('Le mot de passe doit être tapé au clavier : relancez la commande sans --no-interaction.');

            return self::FAILURE;
        }

        if (! $existant) {
            $prenom = trim((string) $this->ask('Prénom'));
            $nom = '';
            while ($nom === '') {
                $nom = trim((string) $this->ask('Nom'));
            }
        }

        $motDePasse = $this->demanderMotDePasse();
        if ($motDePasse === null) {
            $this->error('Trois essais sans succès : aucun compte n\'a été modifié.');

            return self::FAILURE;
        }

        if ($existant) {
            $existant->forceFill(['password' => Hash::make($motDePasse), 'must_change_password' => false])->save();
            $this->info("Mot de passe de {$email} changé.");

            return self::SUCCESS;
        }

        User::create([
            'agency_id' => null,
            'prenom' => $prenom !== '' ? $prenom : null,
            'nom' => $nom,
            'email' => $email,
            'password' => Hash::make($motDePasse),
            'role' => User::ROLE_SUPER_ADMIN,
            'actif' => true,
            'must_change_password' => false,
            // L'adresse est celle de la personne qui lance la commande sur le serveur
            'email_verified_at' => now(),
        ]);
        $this->info("Compte super-admin créé : {$email}. Connectez-vous avec cette adresse et ce mot de passe.");

        return self::SUCCESS;
    }

    private function demanderMotDePasse(): ?string
    {
        for ($essai = 1; $essai <= 3; $essai++) {
            $premier = (string) $this->secret('Mot de passe (' . self::LONGUEUR_MIN . ' caractères minimum, rien ne s\'affiche)');
            if (mb_strlen($premier) < self::LONGUEUR_MIN) {
                $this->warn('Trop court : ' . self::LONGUEUR_MIN . ' caractères minimum.');
                continue;
            }
            if ((string) $this->secret('Le même mot de passe, encore une fois') !== $premier) {
                $this->warn('Les deux mots de passe sont différents.');
                continue;
            }

            return $premier;
        }

        return null;
    }
}
