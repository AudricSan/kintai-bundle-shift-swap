<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** La migration crée la table du bundle, préfixée par le slug, avec une seule ligne par demande. */
final class MigrationTest extends TestCase
{
    public function test_la_table_a_les_colonnes_attendues(): void
    {
        $this->assertTrue(Schema::hasTable('shift_swap_echanges'));
        $this->assertEqualsCanonicalizing(
            ['demande_id', 'store_id', 'demandeur_id', 'collegue_id', 'shift_demandeur_id', 'shift_cible_id', 'statut', 'accepte_par_collegue_le', 'applique_le'],
            Schema::getColumnListing('shift_swap_echanges'),
        );
    }

    public function test_les_fichiers_de_migration_sont_prefixes_par_le_slug(): void
    {
        foreach (glob(__DIR__.'/../database/migrations/*.php') ?: [] as $fichier) {
            $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_shift_swap_/', basename($fichier));
        }
    }

    public function test_une_demande_n_a_qu_une_ligne(): void
    {
        $ligne = ['demande_id' => 1, 'store_id' => 1, 'demandeur_id' => 1, 'collegue_id' => 2, 'shift_demandeur_id' => 1, 'shift_cible_id' => 2, 'statut' => 'en_attente'];
        DB::table('shift_swap_echanges')->insert($ligne);

        $this->expectException(QueryException::class);
        DB::table('shift_swap_echanges')->insert($ligne);
    }

    public function test_la_migration_de_la_revision_4_rend_les_refus_du_collegue_a_la_demande_en_attente(): void
    {
        $base = ['store_id' => 1, 'demandeur_id' => 1, 'collegue_id' => 2, 'shift_demandeur_id' => 1, 'shift_cible_id' => 2];
        DB::table('shift_swap_echanges')->insert([
            [...$base, 'demande_id' => 1, 'statut' => 'refuse_collegue'],
            [...$base, 'demande_id' => 2, 'statut' => 'approuvee'],
            [...$base, 'demande_id' => 3, 'statut' => 'en_attente'],
        ]);

        (require __DIR__.'/../database/migrations/2026_12_06_000200_shift_swap_refus_du_collegue_par_le_moteur.php')->up();

        $this->assertSame(['en_attente', 'approuvee', 'en_attente'], DB::table('shift_swap_echanges')->orderBy('demande_id')->pluck('statut')->all());
    }

    public function test_le_retour_arriere_supprime_la_table(): void
    {
        $migration = require __DIR__.'/../database/migrations/2026_12_05_000100_shift_swap_create_tables.php';
        $migration->down();

        $this->assertFalse(Schema::hasTable('shift_swap_echanges'));
    }
}
