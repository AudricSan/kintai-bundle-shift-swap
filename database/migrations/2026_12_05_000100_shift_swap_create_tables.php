<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Table du bundle « échanges de shifts », dans la base de chaque organisation où il est activé :
 *  - shift_swap_echanges : une ligne par demande d'échange (collègue, deux shifts, accord du collègue, application),
 *    tenue à jour par `TypeEchange::apresChangement`. Son `statut` reprend celui de la demande du moteur
 *    (brouillon, en_attente, approuvee, refusee, annulee) avec une valeur propre au bundle : `refuse_collegue`
 *    (le collègue a refusé ; la demande reste en_attente dans le moteur, qui seul change le statut d'une demande).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_swap_echanges', function (Blueprint $table) {
            // Identifiant de la demande du noyau : pas de clé étrangère, les tables du noyau ne sont pas la propriété du bundle.
            $table->unsignedBigInteger('demande_id')->unique();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('demandeur_id');
            $table->unsignedBigInteger('collegue_id');
            $table->unsignedBigInteger('shift_demandeur_id');
            $table->unsignedBigInteger('shift_cible_id');
            $table->string('statut', 30);
            $table->dateTime('accepte_par_collegue_le')->nullable();
            $table->dateTime('applique_le')->nullable();

            $table->index(['collegue_id', 'statut']);
            $table->index('shift_demandeur_id');
            $table->index('shift_cible_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_swap_echanges');
    }
};
