<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use App\Traits\GardeLeCreateur;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class Fournisseur extends Model
{
    use HasFactory, BelongsToAgency, LogsActivity, GardeLeCreateur;

    // `guarded = ['id']` permet agency_id en mass-assignment.
    // L'auto-injection via le trait BelongsToAgency le pose automatiquement.
    protected $guarded = ['id'];

    /** Types de fournisseur, dans l'ordre des listes. */
    public const TYPES = [
        'billets'    => "Billets d'avion",
        'assurances' => 'Assurances',
        'hotels'     => 'Hôtels',
        'voitures'   => 'Location de voitures',
        'visas'      => 'Visas',
        'impots'     => 'Impôts et taxes',
        'autre'      => 'Autre',
    ];

    /** Type de fournisseur qui sert un type de vente (billet → billets…). */
    public const TYPE_DES_VENTES = [
        Reservation::TYPE_BILLET_AVION => 'billets',
        Reservation::TYPE_ASSURANCE    => 'assurances',
        Reservation::TYPE_HOTEL        => 'hotels',
        Reservation::TYPE_VOITURE      => 'voitures',
        Reservation::TYPE_EVISA        => 'visas',
    ];

    public static function typePourVente(?string $typeVente): ?string
    {
        return self::TYPE_DES_VENTES[$typeVente] ?? null;
    }

    /** Nom sans espaces en trop. */
    public static function nomPropre(?string $nom): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $nom));
    }

    /** Le fournisseur de l'agence qui porte ce nom (la casse et les espaces ne comptent pas). */
    public static function parNom(string $nom): ?self
    {
        return self::query()->whereRaw('LOWER(TRIM(nom)) = ?', [mb_strtolower(self::nomPropre($nom))])->first();
    }

    /**
     * Fournisseur d'une vente (réservation, demande de visa) : un fournisseur enregistré
     * (fournisseur_id), ou un nouveau nom, alors ajouté aux fournisseurs de l'agence, sans
     * doublon. Rien de choisi : aucun fournisseur.
     * Le nom est gardé avec la vente : la dépense d'achat le reprend tel qu'enregistré.
     * Le type du fournisseur suit la vente : un nouveau fournisseur pris pour un billet est
     * un fournisseur de billets ; un fournisseur sans type le reçoit à sa première vente.
     *
     * @return array{fournisseur_id: int|null, fournisseur_nom: string|null}
     */
    public static function pourVente(array $data, ?string $typeVente): array
    {
        $type = self::typePourVente($typeVente);

        if (! empty($data['fournisseur_id'])) {
            $f = self::find($data['fournisseur_id']); // limité à l'agence
            if (! $f) {
                throw ValidationException::withMessages(['fournisseur_id' => "Ce fournisseur n'existe pas dans votre agence."]);
            }
        } else {
            $nom = self::nomPropre($data['fournisseur_nom'] ?? null);
            if ($nom === '') {
                return ['fournisseur_id' => null, 'fournisseur_nom' => null];
            }
            $f = self::parNom($nom) ?? self::create(['nom' => mb_substr($nom, 0, 150), 'type' => $type]);
        }
        if ($type && ! $f->type) {
            $f->update(['type' => $type]);
        }

        return ['fournisseur_id' => $f->id, 'fournisseur_nom' => mb_substr(trim((string) $f->nom), 0, 150)];
    }

    protected static function booted(): void
    {
        // Nouveau nom : il suit dans ses ventes et dans les dépenses à son nom (la page
        // Fournisseurs compte ses achats par le nom : sans cela, ils disparaîtraient).
        static::updated(function (Fournisseur $f) {
            if (! $f->wasChanged('nom')) {
                return;
            }
            $ancien = trim((string) $f->getOriginal('nom'));
            $nouveau = trim((string) $f->nom);
            foreach ([Reservation::class, DemandeVisa::class, DepartPrestation::class] as $vente) {
                $vente::withoutGlobalScopes()->where('agency_id', $f->agency_id)->where('fournisseur_id', $f->id)
                    ->update(['fournisseur_nom' => mb_substr($nouveau, 0, 150)]);
            }
            if ($ancien !== '') {
                Depense::withoutGlobalScopes()->where('agency_id', $f->agency_id)->where('fournisseur_nom', $ancien)
                    ->update(['fournisseur_nom' => $nouveau]);
            }
        });
    }

    public function produits()
    {
        return $this->hasMany(Produit::class);
    }
}
