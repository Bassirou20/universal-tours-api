<?php

namespace App\Imports;

use App\Models\Client;
use App\Support\ClientFilters;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Import Excel dans l'agence courante. Un client reconnu par son email ou son téléphone
 * n'est pas doublé : sa fiche est seulement complétée, rien n'est écrasé.
 */
class ClientsImport implements ToCollection, WithHeadingRow, WithChunkReading, SkipsEmptyRows
{
    public int $inserted = 0;
    public int $updated = 0;
    public int $skipped = 0;
    public array $errors = [];

    private ?array $parEmail = null;
    private array $parTel = [];
    private int $ligne = 1;

    public function collection(Collection $rows)
    {
        $agence = tenant_id();
        abort_if(! $agence, 422, 'Choisissez une agence avant d\'importer des clients.');
        $this->indexer();

        foreach ($rows as $row) {
            $this->ligne++;
            $v = fn (string ...$cles) => trim((string) collect($cles)->map(fn ($c) => $row[$c] ?? null)->first(fn ($x) => filled($x)));
            $d = [
                'prenom'    => $v('prenom', 'first_name'),
                'nom'       => $v('nom', 'nom_complet', 'last_name'),
                'email'     => mb_strtolower($v('email', 'e_mail', 'mail')),
                'telephone' => $v('telephone', 'tel', 'mobile', 'portable', 'phone', 'whatsapp'),
                'adresse'   => $v('adresse'),
                'pays'      => $v('pays'),
            ];
            $d = array_map(fn ($x) => $x === '' ? null : $x, $d);
            $val = Validator::make($d, [
                'nom' => 'required|string|max:100', 'prenom' => 'nullable|string|max:100', 'email' => ['nullable', \App\Support\Saisie::EMAIL, 'max:150'],
                'telephone' => ['nullable', 'string', 'max:50', \App\Support\Saisie::TELEPHONE], 'adresse' => 'nullable|string|max:255', 'pays' => 'nullable|string|max:100',
            ], ['nom.required' => 'Nom manquant.', 'email.email' => 'Email invalide.']);
            if ($val->fails() || (! $d['email'] && ! $d['telephone'])) {
                $this->skipped++;
                $this->errors[] = ['row' => $this->ligne, 'errors' => $val->fails() ? $val->errors()->all() : ['Email ou téléphone requis.']];
                continue;
            }

            // Même téléphone mais autre nom : une famille, pas un doublon
            $tel = $this->cleTel($d['telephone'], $d['prenom'], $d['nom']);
            $existant = ($d['email'] ? ($this->parEmail[$d['email']] ?? null) : null) ?? ($tel ? ($this->parTel[$tel] ?? null) : null);
            if ($existant) {
                $neuf = array_filter($d, fn ($x, $k) => filled($x) && blank($existant->{$k}), ARRAY_FILTER_USE_BOTH);
                $neuf ? ($existant->update($neuf) && $this->updated++) : $this->skipped++;
            } else {
                $existant = Client::create($d + ['agency_id' => $agence]);
                $this->inserted++;
            }
            $this->memoriser($existant);
        }
    }

    public function chunkSize(): int
    {
        return 500;
    }

    private function indexer(): void
    {
        if ($this->parEmail === null) {
            $this->parEmail = [];
            Client::query()->orderBy('id')->each(fn (Client $c) => $this->memoriser($c));
        }
    }

    private function memoriser(Client $c): void
    {
        if ($c->email) {
            $this->parEmail[mb_strtolower($c->email)] = $c;
        }
        if ($t = $this->cleTel($c->telephone, $c->prenom, $c->nom)) {
            $this->parTel[$t] ??= $c;
        }
    }

    private function cleTel(?string $tel, ?string $prenom, ?string $nom): ?string
    {
        $t = ClientFilters::cleTelephone($tel);

        return $t ? $t . '|' . (ClientFilters::cleNom($prenom, $nom) ?? mb_strtolower(trim((string) $nom))) : null;
    }
}
