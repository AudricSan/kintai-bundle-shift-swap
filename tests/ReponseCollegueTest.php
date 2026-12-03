<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\ShiftSwap\Echanges;
use PHPUnit\Framework\Attributes\DataProvider;

/** Accord ou refus du collègue : seul le collègue désigné répond, une seule fois, tant que l'échange l'attend. */
final class ReponseCollegueTest extends TestCase
{
    private const DEMANDE = 7;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('users')->insert([['id' => 10, 'nom' => 'Emma'], ['id' => 20, 'nom' => 'Hugo']]);
        $this->echange('en_attente');
    }

    private function echange(string $statut): void
    {
        DB::table('shift_swap_echanges')->delete();
        DB::table('shift_swap_echanges')->insert([
            'demande_id' => self::DEMANDE, 'store_id' => 1, 'demandeur_id' => 10, 'collegue_id' => 20,
            'shift_demandeur_id' => $this->shift(10, 1, '2099-06-10'), 'shift_cible_id' => $this->shift(20, 1, '2099-06-11'), 'statut' => $statut,
        ]);
    }

    private function ligne(): object
    {
        return (object) (array) DB::table('shift_swap_echanges')->where('demande_id', self::DEMANDE)->first();
    }

    public function test_le_collegue_accepte(): void
    {
        Echanges::repondre(20, self::DEMANDE, true);

        $this->assertNotNull($this->ligne()->accepte_par_collegue_le);
        $this->assertSame('en_attente', $this->ligne()->statut);
    }

    public function test_le_collegue_refuse_la_demande_reste_en_attente_cote_bundle_et_porte_le_refus(): void
    {
        Echanges::repondre(20, self::DEMANDE, false);

        $this->assertSame('refuse_collegue', $this->ligne()->statut);
        $this->assertNull($this->ligne()->accepte_par_collegue_le);
    }

    public function test_un_autre_utilisateur_n_a_pas_le_droit_de_repondre(): void
    {
        foreach ([10, 30] as $intrus) {
            try {
                Echanges::repondre($intrus, self::DEMANDE, true);
                $this->fail('Réponse acceptée d\'un tiers.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertNull($this->ligne()->accepte_par_collegue_le);
    }

    public function test_une_demande_inconnue_est_refusee_comme_un_tiers(): void
    {
        $this->expectException(AuthorizationException::class);
        Echanges::repondre(20, 999, true);
    }

    /** @return array<string, array{string}> */
    public static function statutsQuiNeRepondentPlus(): array
    {
        return ['annulée' => ['annulee'], 'refusée' => ['refusee'], 'approuvée' => ['approuvee'], 'brouillon' => ['brouillon'], 'déjà refusée par le collègue' => ['refuse_collegue']];
    }

    #[DataProvider('statutsQuiNeRepondentPlus')]
    public function test_pas_de_reponse_apres_annulation_refus_ou_decision(string $statut): void
    {
        $this->echange($statut);

        $this->expectException(ValidationException::class);
        Echanges::repondre(20, self::DEMANDE, true);
    }

    public function test_pas_de_seconde_reponse(): void
    {
        Echanges::repondre(20, self::DEMANDE, true);

        $this->expectException(ValidationException::class);
        Echanges::repondre(20, self::DEMANDE, false);
    }

    public function test_la_liste_ne_montre_que_les_echanges_en_attente_de_ce_collegue(): void
    {
        $this->assertCount(1, Echanges::enAttenteDe(20));
        $this->assertSame('Emma', Echanges::enAttenteDe(20)[0]->demandeur);
        $this->assertSame('2099-06-11', Echanges::enAttenteDe(20)[0]->date_cible);
        $this->assertSame([], Echanges::enAttenteDe(10));

        Echanges::repondre(20, self::DEMANDE, true);
        $this->assertSame([], Echanges::enAttenteDe(20));
    }
}
