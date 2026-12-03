<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\ShiftSwap\TypeEchange;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\Statut;

/**
 * `apresChangement` tient la table du bundle à jour et applique l'échange à l'approbation. Sans le moteur du noyau,
 * ces tests appellent le hook comme lui : l'exception d'une approbation impossible annule, côté noyau, le changement
 * de statut ; ici on vérifie qu'elle est levée et qu'aucun shift n'a bougé.
 */
final class ApresChangementTest extends TestCase
{
    private const MAGASIN = 1;

    private const DEMANDEUR = 10;

    private const COLLEGUE = 20;

    private const DEMANDE = 7;

    private TypeEchange $type;

    private int $shiftDemandeur;

    private int $shiftCollegue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type = new TypeEchange;
        $this->affecter(self::DEMANDEUR, self::MAGASIN);
        $this->affecter(self::COLLEGUE, self::MAGASIN);
        $this->shiftDemandeur = $this->shift(self::DEMANDEUR, self::MAGASIN, '2099-06-10');
        $this->shiftCollegue = $this->shift(self::COLLEGUE, self::MAGASIN, '2099-06-11');
    }

    private function vue(Statut $statut): DemandeVue
    {
        return new DemandeVue(self::DEMANDE, 'shift-swap.echange', self::DEMANDEUR, self::MAGASIN, $statut, [
            'shift_demandeur' => $this->shiftDemandeur, 'shift_cible' => $this->shiftCollegue, 'collegue_id' => self::COLLEGUE, 'motif' => '',
        ]);
    }

    /** Dépose et soumet la demande, comme le moteur. */
    private function soumise(): void
    {
        $this->type->apresChangement($this->vue(Statut::Brouillon), null);
        $this->type->apresChangement($this->vue(Statut::EnAttente), Statut::Brouillon);
    }

    private function accord(): void
    {
        DB::table('shift_swap_echanges')->where('demande_id', self::DEMANDE)->update(['accepte_par_collegue_le' => '2099-01-01 00:00:00']);
    }

    private function ligne(): object
    {
        return (object) (array) DB::table('shift_swap_echanges')->where('demande_id', self::DEMANDE)->first();
    }

    private function approuver(): void
    {
        $this->type->apresChangement($this->vue(Statut::Approuvee), Statut::EnAttente);
    }

    private function exigerRefus(callable $action, string $champ = 'action'): void
    {
        try {
            $action();
            $this->fail('Une exception était attendue.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($champ, $e->errors());
        }
    }

    private function rienEcrit(): void
    {
        $this->assertSame(self::DEMANDEUR, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame(self::COLLEGUE, $this->proprietaire($this->shiftCollegue));
        $this->assertSame([], $this->evenements);
    }

    public function test_la_creation_ecrit_une_ligne_sans_accord(): void
    {
        $this->type->apresChangement($this->vue(Statut::Brouillon), null);

        $ligne = $this->ligne();
        $this->assertSame('brouillon', $ligne->statut);
        $this->assertSame(self::COLLEGUE, (int) $ligne->collegue_id);
        $this->assertSame(self::DEMANDEUR, (int) $ligne->demandeur_id);
        $this->assertSame(self::MAGASIN, (int) $ligne->store_id);
        $this->assertSame($this->shiftDemandeur, (int) $ligne->shift_demandeur_id);
        $this->assertSame($this->shiftCollegue, (int) $ligne->shift_cible_id);
        $this->assertNull($ligne->accepte_par_collegue_le);
        $this->assertNull($ligne->applique_le);
        $this->rienEcrit();
    }

    public function test_la_soumission_met_la_ligne_a_jour_sans_accord(): void
    {
        $this->soumise();

        $this->assertSame('en_attente', $this->ligne()->statut);
        $this->assertNull($this->ligne()->accepte_par_collegue_le);
        $this->assertSame(1, DB::table('shift_swap_echanges')->count());
        $this->rienEcrit();
    }

    public function test_la_soumission_reprend_les_shifts_modifies_dans_le_brouillon(): void
    {
        $this->type->apresChangement($this->vue(Statut::Brouillon), null);
        $autre = $this->shift(self::COLLEGUE, self::MAGASIN, '2099-06-15');
        $vue = new DemandeVue(self::DEMANDE, 'shift-swap.echange', self::DEMANDEUR, self::MAGASIN, Statut::EnAttente, [
            'shift_demandeur' => $this->shiftDemandeur, 'shift_cible' => $autre, 'collegue_id' => self::COLLEGUE,
        ]);
        $this->type->apresChangement($vue, Statut::Brouillon);

        $this->assertSame($autre, (int) $this->ligne()->shift_cible_id);
    }

    public function test_approbation_sans_accord_du_collegue_est_refusee(): void
    {
        $this->soumise();

        $this->exigerRefus(fn () => $this->approuver());
        $this->assertSame('en_attente', $this->ligne()->statut);
        $this->rienEcrit();
    }

    public function test_approbation_apres_refus_du_collegue_est_refusee(): void
    {
        $this->soumise();
        DB::table('shift_swap_echanges')->where('demande_id', self::DEMANDE)->update(['statut' => 'refuse_collegue']);

        $this->exigerRefus(fn () => $this->approuver());
        $this->rienEcrit();
    }

    public function test_approbation_avec_accord_inverse_les_deux_shifts_et_emet_les_evenements(): void
    {
        $this->soumise();
        $this->accord();
        $this->approuver();

        $this->assertSame(self::COLLEGUE, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame(self::DEMANDEUR, $this->proprietaire($this->shiftCollegue));
        $this->assertSame('approuvee', $this->ligne()->statut);
        $this->assertNotNull($this->ligne()->applique_le);

        $emis = array_map(fn ($e): array => [$e->shiftId, $e->utilisateurId, $e->magasinId, $e->creation], $this->evenements);
        $this->assertEqualsCanonicalizing([
            [$this->shiftDemandeur, self::COLLEGUE, self::MAGASIN, false],
            [$this->shiftCollegue, self::DEMANDEUR, self::MAGASIN, false],
        ], $emis);
    }

    public function test_les_autres_colonnes_du_shift_ne_changent_pas(): void
    {
        $avant = (array) DB::table('shifts')->where('id', $this->shiftDemandeur)->first();
        $this->soumise();
        $this->accord();
        $this->approuver();
        $apres = (array) DB::table('shifts')->where('id', $this->shiftDemandeur)->first();

        unset($avant['user_id'], $avant['updated_at'], $apres['user_id'], $apres['updated_at']);
        $this->assertSame($avant, $apres);
    }

    public function test_un_shift_supprime_entre_temps_refuse_l_approbation(): void
    {
        $this->soumise();
        $this->accord();
        DB::table('shifts')->where('id', $this->shiftCollegue)->update(['deleted_at' => '2099-01-01 00:00:00']);

        $this->exigerRefus(fn () => $this->approuver());
        $this->assertSame(self::DEMANDEUR, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame([], $this->evenements);
    }

    public function test_un_shift_reaffecte_entre_temps_refuse_l_approbation(): void
    {
        $this->soumise();
        $this->accord();
        DB::table('shifts')->where('id', $this->shiftDemandeur)->update(['user_id' => 30]);

        $this->exigerRefus(fn () => $this->approuver());
        $this->assertSame(30, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame(self::COLLEGUE, $this->proprietaire($this->shiftCollegue));
        $this->assertSame([], $this->evenements);
    }

    public function test_un_shift_devenu_passe_refuse_l_approbation(): void
    {
        $this->soumise();
        $this->accord();
        DB::table('shifts')->where('id', $this->shiftCollegue)->update(['debut_utc' => '2001-01-01 09:00:00', 'fin_utc' => '2001-01-01 17:00:00']);

        $this->exigerRefus(fn () => $this->approuver());
        $this->rienEcrit();
    }

    public function test_un_conflit_de_jour_apparu_entre_temps_refuse_l_approbation(): void
    {
        $this->soumise();
        $this->accord();
        $this->shift(self::DEMANDEUR, self::MAGASIN, '2099-06-11');

        $this->exigerRefus(fn () => $this->approuver());
        $this->rienEcrit();
    }

    public function test_un_shift_passe_dans_un_autre_magasin_refuse_l_approbation(): void
    {
        $this->soumise();
        $this->accord();
        DB::table('shifts')->where('id', $this->shiftCollegue)->update(['store_id' => 2]);

        $this->exigerRefus(fn () => $this->approuver());
        $this->rienEcrit();
    }

    public function test_une_ecriture_qui_echoue_ne_laisse_rien_d_ecrit(): void
    {
        $this->soumise();
        $this->accord();
        // Le second shift ne peut pas être mis à jour : tout doit être annulé, y compris le premier.
        DB::unprepared('CREATE TRIGGER bloque BEFORE UPDATE ON shifts WHEN NEW.id = '.$this->shiftCollegue.' BEGIN SELECT RAISE(ABORT, \'refus\'); END');

        try {
            $this->approuver();
            $this->fail('Une exception était attendue.');
        } catch (\Throwable) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(self::DEMANDEUR, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame([], $this->evenements);
    }

    public function test_refus_ou_annulation_d_une_demande_en_attente_n_ecrit_aucun_shift(): void
    {
        $this->soumise();
        $this->type->apresChangement($this->vue(Statut::Refusee), Statut::EnAttente);
        $this->assertSame('refusee', $this->ligne()->statut);
        $this->rienEcrit();

        DB::table('shift_swap_echanges')->delete();
        $this->soumise();
        $this->type->apresChangement($this->vue(Statut::Annulee), Statut::EnAttente);
        $this->assertSame('annulee', $this->ligne()->statut);
        $this->rienEcrit();
    }

    public function test_l_annulation_apres_refus_du_collegue_passe_la_ligne_a_annulee(): void
    {
        $this->soumise();
        DB::table('shift_swap_echanges')->where('demande_id', self::DEMANDE)->update(['statut' => 'refuse_collegue']);

        $this->type->apresChangement($this->vue(Statut::Annulee), Statut::EnAttente);

        $this->assertSame('annulee', $this->ligne()->statut);
        $this->rienEcrit();
    }

    public function test_l_annulation_d_un_echange_approuve_restitue_les_shifts(): void
    {
        $this->soumise();
        $this->accord();
        $this->approuver();
        $this->evenements = [];

        $this->type->apresChangement($this->vue(Statut::Annulee), Statut::Approuvee);

        $this->assertSame(self::DEMANDEUR, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame(self::COLLEGUE, $this->proprietaire($this->shiftCollegue));
        $this->assertSame('annulee', $this->ligne()->statut);
        $this->assertCount(2, $this->evenements);
    }

    public function test_l_annulation_ne_restitue_pas_un_shift_reaffecte_depuis(): void
    {
        $this->soumise();
        $this->accord();
        $this->approuver();
        $this->evenements = [];
        DB::table('shifts')->where('id', $this->shiftDemandeur)->update(['user_id' => 30]);

        $this->type->apresChangement($this->vue(Statut::Annulee), Statut::Approuvee);

        $this->assertSame(30, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame(self::DEMANDEUR, $this->proprietaire($this->shiftCollegue), 'le second shift n\'est pas rendu seul');
        $this->assertSame('annulee', $this->ligne()->statut);
        $this->assertSame([], $this->evenements);
    }

    public function test_l_annulation_ne_restitue_pas_un_shift_supprime_depuis(): void
    {
        $this->soumise();
        $this->accord();
        $this->approuver();
        DB::table('shifts')->where('id', $this->shiftCollegue)->update(['deleted_at' => '2099-01-01 00:00:00']);

        $this->type->apresChangement($this->vue(Statut::Annulee), Statut::Approuvee);

        $this->assertSame(self::COLLEGUE, $this->proprietaire($this->shiftDemandeur));
    }

    public function test_l_annulation_ne_restitue_pas_si_un_conflit_de_jour_est_apparu(): void
    {
        $this->soumise();
        $this->accord();
        $this->approuver();
        // Le demandeur a reçu le shift du 11, puis un autre shift le 10 : lui rendre celui du 10 ferait deux shifts le même jour.
        $this->shift(self::DEMANDEUR, self::MAGASIN, '2099-06-10');
        $this->evenements = [];

        $this->type->apresChangement($this->vue(Statut::Annulee), Statut::Approuvee);

        $this->assertSame(self::COLLEGUE, $this->proprietaire($this->shiftDemandeur));
        $this->assertSame([], $this->evenements);
    }
}
