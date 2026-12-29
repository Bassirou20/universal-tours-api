<?php

namespace App\Http\Requests;

use App\Models\Produit;
use App\Models\Reservation;
use App\Support\TarifsPassagers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // permettre de changer le client en update
            // Multi-tenancy : le client doit appartenir à l'agence courante
            'client_id' => ['sometimes', 'nullable', existsInTenant('clients')],

            // type optionnel en update
            'type' => ['sometimes', Rule::in(array_diff(Reservation::TYPES, [Reservation::TYPE_EVISA]))],

            // produit/forfait optionnels en update — scopés par agence
            'produit_id' => ['sometimes', 'nullable', existsInTenant('produits')],
            'forfait_id' => ['sometimes', 'nullable', existsInTenant('forfaits')],

            // Statut
            'statut' => ['sometimes', Rule::in(['en_attente', 'confirmee', 'annulee'])],

            // Participants
            'participants' => ['sometimes', 'array'],
            'participants.*.nom' => ['required_with:participants', 'string', 'max:100'],
            'participants.*.prenom' => ['nullable', 'string', 'max:100'],
            'participants.*.age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'participants.*.passport' => ['nullable', 'string', 'max:80'],
            'participants.*.remarques' => ['nullable', 'string', 'max:500'],
            'participants.*.role' => ['nullable', 'string', 'max:50'],

            // Passager / bénéficiaire (UPDATE)
            'passenger_is_client' => ['sometimes', 'boolean'],

            'passenger_id' => ['sometimes', 'nullable', existsInTenant('participants')],

            'passenger' => ['sometimes', 'array'],
            'passenger.nom' => ['required_with:passenger', 'string', 'max:100'],
            'passenger.prenom' => ['nullable', 'string', 'max:100'],
            'passenger.passport' => ['nullable', 'string', 'max:80'],
            'passenger.sexe' => ['nullable', 'in:M,F'],

            // Passagers multiples billet avion (manquait → était ignoré par validated())
            'passengers' => ['sometimes', 'array'],
            'passengers.*.nom' => ['required_with:passengers', 'string', 'max:100'],
            'passengers.*.prenom' => ['nullable', 'string', 'max:100'],
            'passengers.*.passport' => ['nullable', 'string', 'max:80'],
            'passengers.*.sexe' => ['nullable', 'in:M,F'],
            'passengers.*.pnr' => ['nullable', 'string', 'max:50'],
            'passengers.*.prix_achat' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'passengers.*.frais' => ['nullable', 'numeric', 'min:0', 'max:999999999'],

            // Champs vol (root) - tous optionnels + NULLABLE
            'ville_depart'  => ['sometimes', 'nullable', 'string', 'max:100'],
            'ville_arrivee' => ['sometimes', 'nullable', 'string', 'max:100'],
            'date_depart'   => ['sometimes', 'nullable', 'date'], // nullable
            'date_arrivee'  => ['sometimes', 'nullable', 'date'], // nullable
            'compagnie'     => ['sometimes', 'nullable', 'string', 'max:100'],
            'pnr'           => ['sometimes', 'nullable', 'string', 'max:50'],
            'classe'        => ['sometimes', 'nullable', 'string', 'max:50'],

            // Montants
            'montant_sous_total' => ['sometimes', 'nullable', 'numeric'],
            'montant_taxes'      => ['sometimes', 'nullable', 'numeric'],
            'montant_total'      => ['sometimes', 'nullable', 'numeric'],

            // Autres
            'nombre_personnes' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'fournisseur_id' => ['sometimes', 'nullable', 'integer'],
            'fournisseur_nom' => ['sometimes', 'nullable', 'string', 'max:150'],

            // Assurance details (conditionnel)
            'assurance_details' => ['sometimes', 'array'],
            'assurance_details.libelle' => ['required_with:assurance_details', 'string', 'max:255'],
            'assurance_details.date_debut' => ['sometimes', 'nullable', 'date'],
            'assurance_details.date_fin' => ['sometimes', 'nullable', 'date'],

            // E-Visa details (conditionnel)
            'evisa_details' => ['sometimes', 'array'],
            'evisa_details.pays_destination' => ['sometimes', 'nullable', 'string', 'max:150'],
            'evisa_details.type_visa'        => ['sometimes', 'nullable', 'string', 'max:50'],
            'evisa_details.date_voyage'      => ['sometimes', 'nullable', 'date'],
            'evisa_details.duree_sejour'     => ['sometimes', 'nullable', 'string', 'max:100'],

            // Hôtel : détails du séjour
            'hotel_details' => ['sometimes', 'array'],
            'hotel_details.etablissement'       => ['sometimes', 'nullable', 'string', 'max:150'],
            'hotel_details.ville'               => ['sometimes', 'nullable', 'string', 'max:100'],
            'hotel_details.date_arrivee'        => ['required_with:hotel_details', 'date'],
            'hotel_details.date_depart'         => ['required_with:hotel_details', 'date', 'after:hotel_details.date_arrivee'],
            'hotel_details.nb_chambres'         => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'hotel_details.type_chambre'        => ['sometimes', 'nullable', 'string', 'max:60'],
            'hotel_details.pension'             => ['sometimes', 'nullable', 'string', 'max:60'],
            'hotel_details.numero_confirmation' => ['sometimes', 'nullable', 'string', 'max:80'],

            // Voiture : détails de la location
            'car_details' => ['sometimes', 'array'],
            'car_details.vehicule'            => ['sometimes', 'nullable', 'string', 'max:150'],
            'car_details.date_prise'          => ['required_with:car_details', 'date'],
            'car_details.date_restitution'    => ['required_with:car_details', 'date', 'after_or_equal:car_details.date_prise'],
            'car_details.lieu_prise'          => ['sometimes', 'nullable', 'string', 'max:150'],
            'car_details.lieu_restitution'    => ['sometimes', 'nullable', 'string', 'max:150'],
            'car_details.nb_vehicules'        => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'car_details.avec_chauffeur'      => ['sometimes', 'nullable', 'boolean'],
            'car_details.numero_confirmation' => ['sometimes', 'nullable', 'string', 'max:80'],
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($v) {
            /** @var \App\Models\Reservation|null $reservation */
            $reservation = $this->route('reservation');

            $finalType = $this->input('type', $reservation?->type);

            $finalProduitId = $this->exists('produit_id')
                ? $this->input('produit_id')
                : ($reservation?->produit_id);

            $finalForfaitId = $this->exists('forfait_id')
                ? $this->input('forfait_id')
                : ($reservation?->forfait_id);

            // -----------------------------
            // 1) BILLET AVION
            // -----------------------------
            if ($finalType === Reservation::TYPE_BILLET_AVION) {

                if ($v->errors()->isEmpty() && TarifsPassagers::incomplets($this->all(), false)) {
                    $v->errors()->add('passengers', TarifsPassagers::MANQUE);
                }

                if (!is_null($finalProduitId)) {
                    $v->errors()->add('produit_id', "Un billet d'avion ne doit pas être lié à un produit.");
                }
                if (!is_null($finalForfaitId)) {
                    $v->errors()->add('forfait_id', "Un billet d'avion ne doit pas être lié à un forfait.");
                }

                // Comme à la création, le trajet peut rester incomplet (billets importés,
                // trajet connu plus tard) : seules les dates sont contrôlées.

                // cohérence dates seulement si les 2 sont présentes et non null
                if ($this->filled('date_depart') && $this->filled('date_arrivee')) {
                    try {
                        $depart = new \DateTime($this->input('date_depart'));
                        $arrivee = new \DateTime($this->input('date_arrivee'));
                        if ($arrivee < $depart) {
                            $v->errors()->add('date_arrivee', "La date d'arrivée doit être >= à la date de départ.");
                        }
                    } catch (\Exception $e) {
                        // rules date couvrent déjà
                    }
                }

                return;
            }

            // -----------------------------
            // 2) FORFAIT
            // -----------------------------
            if ($finalType === Reservation::TYPE_FORFAIT) {
                if (is_null($finalForfaitId)) {
                    $v->errors()->add('forfait_id', "Le forfait est obligatoire pour une réservation de type forfait.");
                }
                if (!is_null($finalProduitId)) {
                    $v->errors()->add('produit_id', "Un forfait ne doit pas être lié à un produit.");
                }
                return;
            }

            // -----------------------------
            // 3) ASSURANCE
            // -----------------------------
            if ($finalType === Reservation::TYPE_ASSURANCE) {
                if (!is_null($finalProduitId)) {
                    $v->errors()->add('produit_id', "Une assurance ne doit pas être liée à un produit.");
                }
                if (!is_null($finalForfaitId)) {
                    $v->errors()->add('forfait_id', "Une assurance ne doit pas être liée à un forfait.");
                }
                return;
            }

            // -----------------------------
            // 4) E-VISA
            // -----------------------------
            if ($finalType === Reservation::TYPE_EVISA) {
                if (!is_null($finalProduitId)) {
                    $v->errors()->add('produit_id', "Un e-visa ne doit pas être lié à un produit.");
                }
                if (!is_null($finalForfaitId)) {
                    $v->errors()->add('forfait_id', "Un e-visa ne doit pas être lié à un forfait.");
                }
                return;
            }

            if ($this->exists('passenger_id') && $this->input('passenger_id')) {
                $pid = $this->input('passenger_id');
                $reservation = $this->route('reservation');

                $ok = \App\Models\Participant::where('id', $pid)
                    ->where('reservation_id', $reservation->id)
                    ->exists();

                if (!$ok) {
                    $v->errors()->add('passenger_id', "Ce passenger_id n'appartient pas à cette réservation.");
                }
            }

            // -----------------------------
            // 4) HOTEL / VOITURE / EVENEMENT
            // -----------------------------
            if (is_null($finalProduitId)) {
                $v->errors()->add('produit_id', "Le produit est obligatoire pour ce type de réservation.");
                return;
            }

            $produit = Produit::find($finalProduitId);
            if ($produit && $produit->type !== $finalType) {
                $v->errors()->add('produit_id', "Le produit sélectionné ne correspond pas au type de réservation ({$finalType}).");
            }

            if (!is_null($finalForfaitId) && $finalType !== Reservation::TYPE_EVENEMENT) {
                $v->errors()->add('forfait_id', "Le forfait n'est autorisé que pour les réservations de type événement.");
            }
        });
    }

    public function messages(): array
    {
        return [
            'type.in' => 'Type de réservation invalide.',
            'statut.in' => 'Statut invalide.',
        ];
    }
}