<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Illuminate\Support\Facades\DB;
use Kintai\Bundles\ShiftSwap\TypeEchange;
use Kintai\Contract\Demandes\Champ;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\DestinatairesSupplementaires;
use Kintai\Contract\Demandes\DonneesInvalides;
use Kintai\Contract\Demandes\RefusDelegue;
use Kintai\Contract\Demandes\Statut;
use PHPUnit\Framework\Attributes\DataProvider;

/** Règles imposées côté serveur par `valider()` : un test par règle, plus le cas nominal. */
final class TypeEchangeTest extends TestCase
{
    private const MAGASIN = 1;

    private const DEMANDEUR = 10;

    private const COLLEGUE = 20;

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

    /** @return array<string, mixed> */
    private function donnees(?int $demandeur = null, ?int $cible = null): array
    {
        return ['shift_demandeur' => $demandeur ?? $this->shiftDemandeur, 'shift_cible' => $cible ?? $this->shiftCollegue, 'motif' => ' Rendez-vous '];
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return array<string, string>
     */
    private function erreurs(array $donnees, ?int $demandeId = null): array
    {
        try {
            $this->type->valider($donnees, self::DEMANDEUR, self::MAGASIN, $demandeId);
        } catch (DonneesInvalides $e) {
            return $e->erreurs;
        }

        $this->fail('Données acceptées alors qu\'elles devaient être refusées.');
    }

    public function test_les_champs_et_les_permissions(): void
    {
        $champs = $this->type->champs();
        $this->assertSame(['shift_demandeur', 'shift_cible', 'motif'], array_map(fn (Champ $c): string => $c->nom, $champs));
        $this->assertSame([Champ::ENTIER, Champ::ENTIER, Champ::TEXTE_LONG], array_map(fn (Champ $c): string => $c->type, $champs));
        $this->assertTrue($champs[0]->requis);
        $this->assertTrue($champs[1]->requis);
        $this->assertFalse($champs[2]->requis);
        $this->assertSame(500, $champs[2]->max);
        // Un identifiant de shift dépasse vite 1000 (maximum par défaut d'un champ entier) : le plafond est relevé.
        $this->assertGreaterThan(1_000_000, $champs[0]->max);
        $this->assertGreaterThan(1_000_000, $champs[1]->max);
        $this->assertSame('shift_swap.request', $this->type->permissionDemander());
        $this->assertSame('shift_swap.approve', $this->type->permissionApprouver());
        $this->assertSame('echange', $this->type->cle());
    }

    public function test_cas_nominal_renvoie_les_donnees_normalisees(): void
    {
        $this->assertSame(
            ['shift_demandeur' => $this->shiftDemandeur, 'shift_cible' => $this->shiftCollegue, 'collegue_id' => self::COLLEGUE, 'motif' => 'Rendez-vous'],
            $this->type->valider($this->donnees(), self::DEMANDEUR, self::MAGASIN, null),
        );
    }

    public function test_les_identifiants_venus_d_un_formulaire_en_texte_sont_acceptes(): void
    {
        $propres = $this->type->valider(['shift_demandeur' => (string) $this->shiftDemandeur, 'shift_cible' => (string) $this->shiftCollegue], self::DEMANDEUR, self::MAGASIN, null);

        $this->assertSame($this->shiftDemandeur, $propres['shift_demandeur']);
        $this->assertSame('', $propres['motif']);
    }

    public function test_un_identifiant_de_shift_superieur_a_mille_est_accepte(): void
    {
        DB::table('shifts')->where('id', $this->shiftCollegue)->update(['id' => 5001]);

        $propres = $this->type->valider($this->donnees(null, 5001), self::DEMANDEUR, self::MAGASIN, null);

        $this->assertSame(5001, $propres['shift_cible']);
    }

    public function test_shift_inexistant_ou_supprime(): void
    {
        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees(null, 9999)));
        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees(9999, null)));

        DB::table('shifts')->where('id', $this->shiftCollegue)->update(['deleted_at' => '2099-01-01 00:00:00']);
        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees()));
    }

    public function test_le_shift_du_demandeur_doit_lui_appartenir(): void
    {
        $autre = $this->shift(30, self::MAGASIN, '2099-06-12');

        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees($autre, null)));
    }

    public function test_on_ne_s_echange_pas_avec_soi_meme(): void
    {
        $second = $this->shift(self::DEMANDEUR, self::MAGASIN, '2099-06-12');

        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees(null, $second)));
    }

    public function test_le_collegue_doit_etre_affecte_au_magasin(): void
    {
        DB::table('store_user')->where('user_id', self::COLLEGUE)->delete();
        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees()));

        $this->affecter(self::COLLEGUE, self::MAGASIN, false);
        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees()), 'une affectation inactive ne compte pas');
    }

    public function test_les_deux_shifts_doivent_etre_du_magasin_de_la_demande(): void
    {
        $ailleurs = $this->shift(self::COLLEGUE, 2, '2099-06-12');
        $this->affecter(self::COLLEGUE, 2);

        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees(null, $ailleurs)));

        $autreMagasin = $this->shift(self::DEMANDEUR, 2, '2099-06-13');
        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees($autreMagasin, null)));
    }

    public function test_un_shift_passe_est_refuse(): void
    {
        $passe = $this->shift(self::COLLEGUE, self::MAGASIN, '2001-01-01');
        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees(null, $passe)));

        $passeDemandeur = $this->shift(self::DEMANDEUR, self::MAGASIN, '2001-01-02');
        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees($passeDemandeur, null)));
    }

    /** @return array<string, array{string}> */
    public static function statutsQuiBloquent(): array
    {
        return ['en attente' => ['en_attente'], 'approuvée' => ['approuvee']];
    }

    #[DataProvider('statutsQuiBloquent')]
    public function test_un_shift_deja_dans_un_echange_en_attente_ou_approuve_est_refuse(string $statut): void
    {
        $this->echange(99, $statut, $this->shiftDemandeur, $this->shift(30, self::MAGASIN, '2099-07-01'));

        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees()));
        // Même chose côté cible, et quelle que soit la place du shift dans l'autre échange.
        DB::table('shift_swap_echanges')->where('demande_id', 99)->update(['shift_demandeur_id' => 777, 'shift_cible_id' => $this->shiftCollegue]);
        $this->assertArrayHasKey('shift_cible', $this->erreurs($this->donnees()));
    }

    #[DataProvider('statutsSansEffet')]
    public function test_un_echange_brouillon_refuse_ou_annule_ne_bloque_pas(string $statut): void
    {
        $this->echange(99, $statut, $this->shiftDemandeur, $this->shiftCollegue);

        $this->assertSame($this->shiftDemandeur, $this->type->valider($this->donnees(), self::DEMANDEUR, self::MAGASIN, null)['shift_demandeur']);
    }

    /** @return array<string, array{string}> */
    public static function statutsSansEffet(): array
    {
        return ['brouillon' => ['brouillon'], 'refusée' => ['refusee'], 'annulée' => ['annulee']];
    }

    public function test_la_demande_modifiee_s_exclut_de_ses_propres_controles(): void
    {
        $this->echange(99, 'en_attente', $this->shiftDemandeur, $this->shiftCollegue);

        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees(), 100));
        $this->assertSame(self::COLLEGUE, $this->type->valider($this->donnees(), self::DEMANDEUR, self::MAGASIN, 99)['collegue_id']);
    }

    public function test_conflit_de_jour_apres_echange(): void
    {
        // Le demandeur reçoit le shift du 11 : il en a déjà un autre ce jour-là.
        $this->shift(self::DEMANDEUR, self::MAGASIN, '2099-06-11');
        $erreurs = $this->erreurs($this->donnees());
        $this->assertArrayHasKey('shift_cible', $erreurs);
        $this->assertStringContainsString('2099-06-11', $erreurs['shift_cible']);
    }

    public function test_conflit_de_jour_cote_collegue(): void
    {
        $this->shift(self::COLLEGUE, self::MAGASIN, '2099-06-10');

        $this->assertArrayHasKey('shift_demandeur', $this->erreurs($this->donnees()));
    }

    public function test_deux_shifts_du_meme_jour_s_echangent_sans_conflit(): void
    {
        $memeJour = $this->shift(self::COLLEGUE, self::MAGASIN, '2099-06-10');

        $this->assertSame($memeJour, $this->type->valider($this->donnees(null, $memeJour), self::DEMANDEUR, self::MAGASIN, null)['shift_cible']);
    }

    public function test_un_shift_supprime_ne_cree_pas_de_conflit(): void
    {
        $this->shift(self::DEMANDEUR, self::MAGASIN, '2099-06-11', '2099-01-01 00:00:00');

        $this->assertSame(self::COLLEGUE, $this->type->valider($this->donnees(), self::DEMANDEUR, self::MAGASIN, null)['collegue_id']);
    }

    public function test_le_resume_est_traduit_dans_les_trois_langues(): void
    {
        $vue = new DemandeVue(5, 'shift-swap.echange', self::DEMANDEUR, self::MAGASIN, Statut::EnAttente, ['shift_demandeur' => $this->shiftDemandeur, 'shift_cible' => $this->shiftCollegue, 'collegue_id' => self::COLLEGUE]);

        foreach (['fr', 'en', 'ja'] as $code) {
            $this->langue($code);
            $resume = $this->type->resume($vue);
            $this->assertStringContainsString('2099-06-10', $resume);
            $this->assertStringContainsString('2099-06-11', $resume);
            $this->assertStringNotContainsString('shift_swap.', $resume);
        }
    }

    private function vue(Statut $statut = Statut::EnAttente): DemandeVue
    {
        return new DemandeVue(5, 'shift-swap.echange', self::DEMANDEUR, self::MAGASIN, $statut, ['shift_demandeur' => $this->shiftDemandeur, 'shift_cible' => $this->shiftCollegue, 'collegue_id' => self::COLLEGUE]);
    }

    public function test_le_type_declare_le_refus_delegue_et_les_destinataires_supplementaires(): void
    {
        $this->assertInstanceOf(RefusDelegue::class, $this->type);
        $this->assertInstanceOf(DestinatairesSupplementaires::class, $this->type);
    }

    public function test_le_collegue_est_notifie_de_chaque_changement(): void
    {
        foreach ([Statut::EnAttente, Statut::Approuvee, Statut::Refusee, Statut::Annulee] as $statut) {
            $this->assertSame([self::COLLEGUE], $this->type->destinatairesSupplementaires($this->vue($statut), $statut));
        }
    }

    public function test_seul_le_collegue_designe_peut_refuser_tant_qu_il_n_a_pas_accepte(): void
    {
        $this->echange(5, 'en_attente', $this->shiftDemandeur, $this->shiftCollegue);
        DB::table('shift_swap_echanges')->where('demande_id', 5)->update(['collegue_id' => self::COLLEGUE]);

        $this->assertTrue($this->type->peutRefuser($this->vue(), self::COLLEGUE));
        $this->assertFalse($this->type->peutRefuser($this->vue(), self::DEMANDEUR), 'le demandeur n\'est pas son propre délégué');
        $this->assertFalse($this->type->peutRefuser($this->vue(), 30), 'un tiers ne refuse pas');
    }

    public function test_le_collegue_ne_peut_plus_refuser_apres_son_accord(): void
    {
        $this->echange(5, 'en_attente', $this->shiftDemandeur, $this->shiftCollegue);
        DB::table('shift_swap_echanges')->where('demande_id', 5)->update(['collegue_id' => self::COLLEGUE, 'accepte_par_collegue_le' => '2099-01-01 00:00:00']);

        $this->assertFalse($this->type->peutRefuser($this->vue(), self::COLLEGUE));
    }

    public function test_le_collegue_ne_peut_pas_refuser_une_demande_inconnue_du_bundle(): void
    {
        $this->assertFalse($this->type->peutRefuser($this->vue(), self::COLLEGUE));
    }

    public function test_les_messages_sont_traduits_dans_les_trois_langues(): void
    {
        foreach (['fr', 'en', 'ja'] as $code) {
            $this->langue($code);
            $erreurs = $this->erreurs($this->donnees(null, 9999));
            $this->assertStringNotContainsString('shift_swap.', $erreurs['shift_cible'], $code);
        }
    }

    private function echange(int $demandeId, string $statut, int $shiftDemandeur, int $shiftCible): void
    {
        DB::table('shift_swap_echanges')->insert([
            'demande_id' => $demandeId, 'store_id' => self::MAGASIN, 'demandeur_id' => 30, 'collegue_id' => 31,
            'shift_demandeur_id' => $shiftDemandeur, 'shift_cible_id' => $shiftCible, 'statut' => $statut,
        ]);
    }
}
