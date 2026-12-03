<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Révision 4 du contrat : le collègue refuse par le moteur du noyau (refus délégué, demande `refusee`), le bundle n'a
 * plus d'état de refus propre. Un échange resté à `refuse_collegue` (ancien état, la demande étant toujours en attente
 * dans le moteur) redevient `en_attente`, comme sa demande : la table reflète de nouveau le moteur. Le collègue peut
 * alors l'accepter ou, depuis l'écran de la demande, la refuser ; son approbation reste bloquée tant qu'il n'a pas accepté.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('shift_swap_echanges')->where('statut', 'refuse_collegue')->update(['statut' => 'en_attente']);
    }

    /** Rien à défaire : l'ancien état propre n'existe plus et les lignes converties ne sont pas identifiables. */
    public function down(): void {}
};
