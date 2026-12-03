<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Demandes\Champ;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\DestinatairesSupplementaires;
use Kintai\Contract\Demandes\DonneesInvalides;
use Kintai\Contract\Demandes\RefusDelegue;
use Kintai\Contract\Demandes\Statut;
use Kintai\Contract\Demandes\TypeDeDemande;
use Kintai\Contract\Shifts\EcritureRefusee;
use Kintai\Contract\Shifts\EcritureShifts;

/**
 * Demande d'échange : l'employé propose l'un de ses shifts contre celui d'un collègue du même magasin. Le moteur du
 * noyau porte le cycle de vie (statuts, approbateurs, historique, notifications, écrans) ; le bundle tient sa table
 * `shift_swap_echanges` (collègue, accord du collègue) et applique l'échange, à l'approbation, sur le planning.
 *
 * Révision 4 du contrat : le collègue est notifié des changements (`DestinatairesSupplementaires`) et refuse par le moteur
 * (`RefusDelegue` : demande `refusee`, jamais d'approbation) ; l'accord reste dans la table du bundle. L'échange s'écrit par
 * `EcritureShifts` (deux réassignations), donc avec les droits, le journal d'activité, le webhook et `ShiftEnregistre` du noyau.
 */
final class TypeEchange implements DestinatairesSupplementaires, RefusDelegue, TypeDeDemande
{
    /** Plafond d'un identifiant de shift : le maximum par défaut d'un champ entier (1000) rejetterait les vrais identifiants. */
    private const ID_MAX = 2147483647;

    public function cle(): string
    {
        return 'echange';
    }

    public function libelle(): string
    {
        return 'shift_swap.type';
    }

    public function permissionDemander(): string
    {
        return 'shift_swap.request';
    }

    public function permissionApprouver(): string
    {
        return 'shift_swap.approve';
    }

    public function champs(): array
    {
        return [
            new Champ('shift_demandeur', Champ::ENTIER, 'shift_swap.field_mine', true, self::ID_MAX),
            new Champ('shift_cible', Champ::ENTIER, 'shift_swap.field_target', true, self::ID_MAX),
            new Champ('motif', Champ::TEXTE_LONG, 'shift_swap.field_reason', false, 500),
        ];
    }

    public function valider(array $donnees, int $demandeurId, int $storeId, ?int $demandeId): array
    {
        $idMien = (int) ($donnees['shift_demandeur'] ?? 0);
        $idCible = (int) ($donnees['shift_cible'] ?? 0);
        $shifts = Echanges::shifts([$idMien, $idCible]);
        $mien = $shifts[$idMien] ?? null;
        $cible = $shifts[$idCible] ?? null;

        if ($mien === null || $idMien === $idCible) {
            throw new DonneesInvalides(['shift_demandeur' => __('shift_swap.error_shift_missing')]);
        }

        if ($cible === null) {
            throw new DonneesInvalides(['shift_cible' => __('shift_swap.error_shift_missing')]);
        }

        if ((int) $mien->store_id !== $storeId) {
            throw new DonneesInvalides(['shift_demandeur' => __('shift_swap.error_other_store')]);
        }

        if ((int) $cible->store_id !== $storeId) {
            throw new DonneesInvalides(['shift_cible' => __('shift_swap.error_other_store')]);
        }

        if ((int) $mien->user_id !== $demandeurId) {
            throw new DonneesInvalides(['shift_demandeur' => __('shift_swap.error_not_yours')]);
        }

        $collegueId = (int) $cible->user_id;

        if ($collegueId === $demandeurId) {
            throw new DonneesInvalides(['shift_cible' => __('shift_swap.error_self')]);
        }

        $affecte = DB::table('store_user')->where('store_id', $storeId)->where('user_id', $collegueId)->where('actif', true)->exists();

        if (! $affecte) {
            throw new DonneesInvalides(['shift_cible' => __('shift_swap.error_colleague_store')]);
        }

        if (Echanges::estPasse($mien)) {
            throw new DonneesInvalides(['shift_demandeur' => __('shift_swap.error_past')]);
        }

        if (Echanges::estPasse($cible)) {
            throw new DonneesInvalides(['shift_cible' => __('shift_swap.error_past')]);
        }

        // Un shift ne peut être dans deux échanges à la fois (en attente ou approuvé), quelle que soit sa place dans l'autre.
        $pris = DB::table(Echanges::TABLE)
            ->whereIn('statut', Echanges::STATUTS_ACTIFS)
            ->when($demandeId !== null, fn ($q) => $q->where('demande_id', '!=', $demandeId))
            ->where(fn ($q) => $q->whereIn('shift_demandeur_id', [$idMien, $idCible])->orWhereIn('shift_cible_id', [$idMien, $idCible]));

        foreach ($pris->get(['shift_demandeur_id', 'shift_cible_id']) as $autre) {
            $champs = [];

            foreach ([(int) $autre->shift_demandeur_id, (int) $autre->shift_cible_id] as $idPris) {
                $idPris === $idMien && $champs['shift_demandeur'] = __('shift_swap.error_already');
                $idPris === $idCible && $champs['shift_cible'] = __('shift_swap.error_already');
            }

            throw new DonneesInvalides($champs);
        }

        // Après l'échange, aucun des deux n'a deux shifts le même jour (les deux shifts échangés sont mis de côté).
        $jour = Echanges::conflitDeJour($demandeurId, $cible, [$idMien, $idCible]);

        if ($jour !== null) {
            throw new DonneesInvalides(['shift_cible' => __('shift_swap.error_conflict', ['date' => $jour])]);
        }

        $jour = Echanges::conflitDeJour($collegueId, $mien, [$idMien, $idCible]);

        if ($jour !== null) {
            throw new DonneesInvalides(['shift_demandeur' => __('shift_swap.error_conflict_colleague', ['date' => $jour])]);
        }

        return [
            'shift_demandeur' => $idMien,
            'shift_cible' => $idCible,
            'collegue_id' => $collegueId,
            'motif' => trim((string) ($donnees['motif'] ?? '')),
        ];
    }

    public function resume(DemandeVue $demande): string
    {
        $idMien = (int) ($demande->donnees['shift_demandeur'] ?? 0);
        $idCible = (int) ($demande->donnees['shift_cible'] ?? 0);
        $collegueId = (int) ($demande->donnees['collegue_id'] ?? 0);
        $shifts = Echanges::shifts([$idMien, $idCible]);
        $nom = $collegueId > 0 ? DB::table('users')->where('id', $collegueId)->value('nom') : null;

        return __('shift_swap.summary', [
            'mien' => isset($shifts[$idMien]) ? (string) $shifts[$idMien]->date_locale : '#'.$idMien,
            'cible' => isset($shifts[$idCible]) ? (string) $shifts[$idCible]->date_locale : '#'.$idCible,
            'collegue' => is_string($nom) && $nom !== '' ? $nom : '#'.$collegueId,
        ]);
    }

    /** Le collègue est tenu au courant de chaque changement hors brouillon (le noyau écarte le demandeur et l'acteur). */
    public function destinatairesSupplementaires(DemandeVue $demande, Statut $nouveau): array
    {
        $collegueId = (int) ($demande->donnees['collegue_id'] ?? 0);

        return $collegueId > 0 ? [$collegueId] : [];
    }

    /**
     * Le collègue désigné refuse l'échange par le moteur, tant qu'il n'a pas accepté : une seule réponse, comme avant. Le
     * moteur ne lui donne jamais l'approbation ; le demandeur n'est pas son propre délégué (revérifié par le noyau).
     */
    public function peutRefuser(DemandeVue $demande, int $acteurId): bool
    {
        if ($acteurId === $demande->demandeurId || $acteurId !== (int) ($demande->donnees['collegue_id'] ?? 0)) {
            return false;
        }

        $ligne = DB::table(Echanges::TABLE)->where('demande_id', $demande->id)->first(['accepte_par_collegue_le']);

        return $ligne !== null && $ligne->accepte_par_collegue_le === null;
    }

    public function apresChangement(DemandeVue $demande, ?Statut $ancien): void
    {
        DB::transaction(function () use ($demande, $ancien): void {
            $actuelle = DB::table(Echanges::TABLE)->where('demande_id', $demande->id)->lockForUpdate()->first();

            if ($demande->statut === Statut::Approuvee) {
                $this->appliquer($demande, $actuelle);

                return;
            }

            if ($demande->statut === Statut::Annulee && $ancien === Statut::Approuvee) {
                $this->restituer($demande, $actuelle);
            }

            $this->enregistrer($demande, $ancien, $actuelle);
        });
    }

    /**
     * Reflète la demande dans la table du bundle (insertion à la création, mise à jour ensuite). Un brouillon modifié
     * ne rappelle pas ce hook : la soumission reprend donc tout depuis les données de la demande. L'accord du collègue
     * est remis à zéro tant que la demande n'est pas soumise.
     */
    private function enregistrer(DemandeVue $demande, ?Statut $ancien, ?object $actuelle): void
    {
        $accord = $actuelle?->accepte_par_collegue_le;

        if ($demande->statut === Statut::Brouillon || $ancien === Statut::Brouillon) {
            $accord = null;
        }

        DB::table(Echanges::TABLE)->updateOrInsert(['demande_id' => $demande->id], [
            'store_id' => $demande->storeId,
            'demandeur_id' => $demande->demandeurId,
            'collegue_id' => (int) $demande->donnees['collegue_id'],
            'shift_demandeur_id' => (int) $demande->donnees['shift_demandeur'],
            'shift_cible_id' => (int) $demande->donnees['shift_cible'],
            'statut' => $demande->statut->value,
            'accepte_par_collegue_le' => $accord,
            'applique_le' => $actuelle?->applique_le,
        ]);
    }

    /**
     * Approbation : applique l'échange. Toutes les vérifications du bundle passent avant la première écriture ; au moindre
     * refus (les siens ou celui du service d'écriture du noyau) une exception annule, côté noyau, le changement de statut
     * et les écritures déjà faites, car le hook tourne dans la transaction du moteur. Les deux lignes de shift sont
     * verrouillées (le moteur ne verrouille que la ligne du demandeur, pas celle du collègue).
     */
    private function appliquer(DemandeVue $demande, ?object $actuelle): void
    {
        if ($actuelle === null) {
            throw $this->refus('shift_swap.error_unknown');
        }

        if ($actuelle->accepte_par_collegue_le === null) {
            throw $this->refus('shift_swap.error_not_accepted');
        }

        $idMien = (int) $actuelle->shift_demandeur_id;
        $idCible = (int) $actuelle->shift_cible_id;
        $demandeurId = (int) $actuelle->demandeur_id;
        $collegueId = (int) $actuelle->collegue_id;
        $shifts = Echanges::shifts([$idMien, $idCible], verrou: true);
        $mien = $shifts[$idMien] ?? null;
        $cible = $shifts[$idCible] ?? null;

        // Supprimé, réaffecté ou déplacé dans un autre magasin depuis la demande : l'approbation est refusée.
        if ($mien === null || $cible === null
            || (int) $mien->user_id !== $demandeurId || (int) $cible->user_id !== $collegueId
            || (int) $mien->store_id !== $demande->storeId || (int) $cible->store_id !== $demande->storeId) {
            throw $this->refus('shift_swap.error_shift_changed');
        }

        if (Echanges::estPasse($mien) || Echanges::estPasse($cible)) {
            throw $this->refus('shift_swap.error_past_apply');
        }

        $jour = Echanges::conflitDeJour($demandeurId, $cible, [$idMien, $idCible])
            ?? Echanges::conflitDeJour($collegueId, $mien, [$idMien, $idCible]);

        if ($jour !== null) {
            throw $this->refus('shift_swap.error_conflict_apply', ['date' => $jour]);
        }

        // L'acteur des écritures est celui qui approuve : le service du noyau exige son droit de modifier les shifts du magasin.
        $acteurId = $this->acteur($demande->id) ?? throw $this->refus('shift_swap.error_write_forbidden');

        try {
            $this->inverser($acteurId, $mien, $cible, $collegueId, $demandeurId);
        } catch (EcritureRefusee $e) {
            // Droit manquant : message du bundle ; sinon (chevauchement, absence...) le message, déjà traduit, du noyau.
            throw $e->nonAutorise ? $this->refus('shift_swap.error_write_forbidden') : ValidationException::withMessages(['action' => $this->message($e)]);
        }

        DB::table(Echanges::TABLE)->where('demande_id', $demande->id)->update(['statut' => Statut::Approuvee->value, 'applique_le' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Annulation d'un échange approuvé : les shifts sont rendus seulement s'ils sont encore dans l'état issu de
     * l'échange (règle de l'ancien bundle). Sinon, ou si le rendre créerait deux shifts le même jour, rien n'est écrit :
     * l'annulation passe quand même (le moteur n'a pas d'autre moyen de révoquer) et aucun message n'est possible ici.
     * Il en va de même si le noyau refuse l'écriture (droit manquant du demandeur qui annule sa propre demande, chevauchement,
     * absence) : les deux réassignations sont dans un point de sauvegarde, donc jamais un seul shift rendu.
     */
    private function restituer(DemandeVue $demande, ?object $actuelle): void
    {
        $acteurId = $actuelle === null ? null : $this->acteur($demande->id);

        if ($actuelle === null || $acteurId === null) {
            return;
        }

        $idMien = (int) $actuelle->shift_demandeur_id;
        $idCible = (int) $actuelle->shift_cible_id;
        $demandeurId = (int) $actuelle->demandeur_id;
        $collegueId = (int) $actuelle->collegue_id;
        $shifts = Echanges::shifts([$idMien, $idCible], verrou: true);
        $mien = $shifts[$idMien] ?? null;
        $cible = $shifts[$idCible] ?? null;

        // Encore échangés : le shift du demandeur est chez le collègue, celui du collègue chez le demandeur.
        if ($mien === null || $cible === null || (int) $mien->user_id !== $collegueId || (int) $cible->user_id !== $demandeurId) {
            return;
        }

        if (Echanges::conflitDeJour($demandeurId, $mien, [$idMien, $idCible]) !== null || Echanges::conflitDeJour($collegueId, $cible, [$idMien, $idCible]) !== null) {
            return;
        }

        try {
            DB::transaction(fn () => $this->inverser($acteurId, $mien, $cible, $demandeurId, $collegueId));
        } catch (EcritureRefusee) {
            // Rien n'est rendu : le point de sauvegarde a défait la première réassignation si la seconde a échoué.
        }
    }

    /** Donne le premier shift à `$versPremier` et le second à `$versSecond`, par le service du noyau (droits, chevauchement, journal, webhook, événement). */
    private function inverser(int $acteurId, object $premier, object $second, int $versPremier, int $versSecond): void
    {
        $ecriture = app(EcritureShifts::class);

        $ecriture->reassigner($acteurId, (int) $premier->id, $versPremier);
        $ecriture->reassigner($acteurId, (int) $second->id, $versSecond);
    }

    /** Auteur du changement en cours : le moteur le trace dans l'historique de la demande avant d'appeler le hook. */
    private function acteur(int $demandeId): ?int
    {
        $acteur = DB::table('demande_evenements')->where('demande_id', $demandeId)->orderByDesc('id')->value('acteur_id');

        return $acteur === null ? null : (int) $acteur;
    }

    private function message(EcritureRefusee $e): string
    {
        $premier = array_values($e->erreurs)[0] ?? '';

        return $premier !== '' ? $premier : $e->getMessage();
    }

    /** @param  array<string, scalar>  $parametres */
    private function refus(string $cle, array $parametres = []): ValidationException
    {
        return ValidationException::withMessages(['action' => __($cle, $parametres)]);
    }
}
