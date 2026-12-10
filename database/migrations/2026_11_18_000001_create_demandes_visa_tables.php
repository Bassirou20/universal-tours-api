<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Les demandes de visa deviennent une entité à part entière (et non plus un
 * type de réservation).
 *
 *  - demandes_visa             : le dossier (client payeur, destination, étapes, montants)
 *  - demandes_visa_demandeurs  : chaque personne (identité, passeport, photo, décision)
 *  - evisa_documents           : pièces rattachées au dossier et, si besoin, à un demandeur
 *  - factures.demande_visa_id  : facture du dossier (sans réservation)
 *
 * Reprise des données : chaque réservation de type « evisa » devient une demande
 * de visa (même référence), avec ses demandeurs, ses pièces et sa facture
 * (paiements compris). La réservation d'origine est archivée (soft delete) et
 * tracée dans demandes_visa.legacy_reservation_id ; down() sait la restaurer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demandes_visa', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 40)->nullable();

            $table->string('pays_destination', 150);
            $table->string('type_visa', 50)->nullable();
            $table->date('date_voyage')->nullable();
            $table->date('date_retour')->nullable();
            $table->string('duree_sejour', 100)->nullable();

            // Étapes du dossier : constitution → depose → en_traitement → decide → restitue (ou annule)
            $table->string('statut', 20)->default('constitution');
            $table->date('date_depot')->nullable();
            $table->date('date_decision')->nullable();
            $table->date('date_restitution')->nullable();

            // Montants PAR DEMANDEUR ; montant_total = (consulaires + service) × demandeurs
            $table->decimal('frais_consulaires', 14, 2)->default(0);
            $table->decimal('frais_service', 14, 2)->default(0);
            $table->decimal('montant_total', 14, 2)->default(0);

            $table->text('notes')->nullable();
            $table->unsignedBigInteger('legacy_reservation_id')->nullable(); // dossier repris d'une réservation e-visa
            $table->timestamps();
            $table->softDeletes();

            $table->index(['agency_id', 'statut']);
        });

        Schema::create('demandes_visa_demandeurs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignId('demande_visa_id')->constrained('demandes_visa')->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);

            // Identité
            $table->string('nom', 100);
            $table->string('prenom', 100)->nullable();
            $table->string('sexe', 1)->nullable();                 // M | F
            $table->date('date_naissance')->nullable();
            $table->string('lieu_naissance', 120)->nullable();
            $table->string('nationalite', 80)->nullable();
            $table->string('profession', 120)->nullable();
            $table->string('situation_familiale', 30)->nullable();
            $table->string('photo_path')->nullable();               // stockage privé

            // Coordonnées
            $table->string('telephone', 40)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('adresse', 255)->nullable();

            // Passeport
            $table->string('passeport_numero', 40)->nullable();
            $table->date('passeport_delivrance')->nullable();
            $table->date('passeport_expiration')->nullable();
            $table->string('passeport_lieu', 120)->nullable();

            // Décision individuelle
            $table->string('decision', 20)->default('en_attente'); // en_attente | accorde | refuse
            $table->string('visa_numero', 60)->nullable();
            $table->date('visa_debut')->nullable();
            $table->date('visa_fin')->nullable();
            $table->text('motif_refus')->nullable();

            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('evisa_documents', function (Blueprint $table) {
            $table->foreignId('demande_visa_id')->nullable()->after('reservation_id')
                ->constrained('demandes_visa')->cascadeOnDelete();
            $table->foreignId('demandeur_id')->nullable()->after('demande_visa_id')
                ->constrained('demandes_visa_demandeurs')->nullOnDelete();
        });
        DB::statement('ALTER TABLE evisa_documents MODIFY reservation_id BIGINT UNSIGNED NULL');

        Schema::table('factures', function (Blueprint $table) {
            $table->foreignId('demande_visa_id')->nullable()->after('reservation_id')
                ->constrained('demandes_visa')->nullOnDelete();
        });

        $this->migrerReservationsEvisa();
    }

    /** Reprise des réservations e-visa existantes. */
    private function migrerReservationsEvisa(): void
    {
        $statutMap = [
            'constitution' => 'constitution', 'depose' => 'depose', 'en_traitement' => 'en_traitement',
            'accorde' => 'decide', 'refuse' => 'decide', 'restitue' => 'restitue',
        ];

        $reservations = DB::table('reservations')->where('type', 'evisa')->whereNull('deleted_at')->get();

        foreach ($reservations as $r) {
            $d = DB::table('reservation_evisa_details')->where('reservation_id', $r->id)->first();
            $ancienStatut = $d->evisa_statut ?? 'constitution';

            $participants = DB::table('participants')->where('reservation_id', $r->id)
                ->whereNull('deleted_at')->orderBy('id')->get();
            $client = $r->client_id ? DB::table('clients')->where('id', $r->client_id)->first() : null;

            // Demandeurs : participants, sinon le client lui-même
            $demandeurs = $participants->map(fn ($p) => [
                'nom' => $p->nom, 'prenom' => $p->prenom, 'passeport_numero' => $p->passeport, 'notes' => $p->remarques,
                'telephone' => null, 'email' => null,
            ])->all();
            if (! $demandeurs && $client) {
                $demandeurs[] = [
                    'nom' => $client->nom, 'prenom' => $client->prenom, 'passeport_numero' => null, 'notes' => null,
                    'telephone' => $client->telephone ?? null, 'email' => $client->email ?? null,
                ];
            }
            $nb = max(1, count($demandeurs));

            $demandeId = DB::table('demandes_visa')->insertGetId([
                'agency_id'             => $r->agency_id,
                'client_id'             => $r->client_id,
                'reference'             => $r->reference,
                'pays_destination'      => ($d->pays_destination ?? null) ?: '—',
                'type_visa'             => $d->type_visa ?? null,
                'date_voyage'           => $d->date_voyage ?? null,
                'duree_sejour'          => $d->duree_sejour ?? null,
                'statut'                => $statutMap[$ancienStatut] ?? 'constitution',
                'frais_consulaires'     => round(((float) $r->montant_sous_total) / $nb, 2),
                'frais_service'         => round(((float) $r->montant_taxes) / $nb, 2),
                'montant_total'         => (float) $r->montant_total,
                'notes'                 => $r->notes,
                'legacy_reservation_id' => $r->id,
                'created_at'            => $r->created_at,
                'updated_at'            => now(),
            ]);

            $decision = match ($ancienStatut) { 'accorde' => 'accorde', 'refuse' => 'refuse', default => 'en_attente' };
            foreach (array_values($demandeurs) as $i => $dm) {
                DB::table('demandes_visa_demandeurs')->insert($dm + [
                    'agency_id' => $r->agency_id, 'demande_visa_id' => $demandeId, 'position' => $i,
                    'decision' => $decision, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            DB::table('evisa_documents')->where('reservation_id', $r->id)
                ->update(['demande_visa_id' => $demandeId, 'reservation_id' => null]);
            DB::table('factures')->where('reservation_id', $r->id)
                ->update(['demande_visa_id' => $demandeId, 'reservation_id' => null]);

            // La réservation d'origine est archivée (restaurée par down())
            DB::table('reservations')->where('id', $r->id)->update(['deleted_at' => now()]);
        }
    }

    public function down(): void
    {
        // Restaure les réservations d'origine et leur rend factures et pièces
        foreach (DB::table('demandes_visa')->whereNotNull('legacy_reservation_id')->get() as $dv) {
            DB::table('factures')->where('demande_visa_id', $dv->id)
                ->update(['reservation_id' => $dv->legacy_reservation_id, 'demande_visa_id' => null]);
            DB::table('evisa_documents')->where('demande_visa_id', $dv->id)
                ->update(['reservation_id' => $dv->legacy_reservation_id, 'demande_visa_id' => null, 'demandeur_id' => null]);
            DB::table('reservations')->where('id', $dv->legacy_reservation_id)->update(['deleted_at' => null]);
        }
        // Pièces créées après la migration (sans réservation) : supprimées avec leur dossier
        DB::table('evisa_documents')->whereNull('reservation_id')->delete();

        Schema::table('factures', function (Blueprint $table) {
            $table->dropConstrainedForeignId('demande_visa_id');
        });
        Schema::table('evisa_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('demandeur_id');
            $table->dropConstrainedForeignId('demande_visa_id');
        });
        DB::statement('ALTER TABLE evisa_documents MODIFY reservation_id BIGINT UNSIGNED NOT NULL');
        Schema::dropIfExists('demandes_visa_demandeurs');
        Schema::dropIfExists('demandes_visa');
    }
};
