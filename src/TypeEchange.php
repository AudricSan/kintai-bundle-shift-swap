<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Demandes\Champ;
use Kintai\Contract\Demandes\DemandeVue;
use Kintai\Contract\Demandes\DonneesInvalides;
use Kintai\Contract\Demandes\Statut;
use Kintai\Contract\Demandes\TypeDeDemande;
use Kintai\Contract\Evenements\ShiftEnregistre;
use Throwable;

/**
 * Demande d'échange : l'employé propose l'un de ses shifts contre celui d'un collègue du même magasin. Le moteur du
 * noyau porte le cycle de vie (statuts, approbateurs, historique, notifications, écrans) ; le bundle tient sa table
 * `shift_swap_echanges` (collègue, accord du collègue) et applique l'échange, à l'approbation, sur la table `shifts`.
 *
 * Écriture directe dans `shifts` (inversion de `user_id`) : le journal d'activité et le webhook `shift.updated` du noyau,
 * qui vivent dans son point d'écriture, sont contournés ; le bundle émet seulement `ShiftEnregistre` (révision 3).
 */
final class TypeEchange implements TypeDeDemande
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
     * est remis à zéro tant que la demande n'est pas soumise, et un refus du collègue survit tant que la demande reste
     * en attente dans le moteur.
     */
    private function enregistrer(DemandeVue $demande, ?Statut $ancien, ?object $actuelle): void
    {
        $statut = $demande->statut->value;
        $accord = $actuelle?->accepte_par_collegue_le;

        if ($actuelle !== null && $actuelle->statut === Echanges::REFUSE_COLLEGUE && $demande->statut === Statut::EnAttente) {
            $statut = Echanges::REFUSE_COLLEGUE;
        }

        if ($demande->statut === Statut::Brouillon || $ancien === Statut::Brouillon) {
            $accord = null;
        }

        DB::table(Echanges::TABLE)->updateOrInsert(['demande_id' => $demande->id], [
            'store_id' => $demande->storeId,
            'demandeur_id' => $demande->demandeurId,
            'collegue_id' => (int) $demande->donnees['collegue_id'],
            'shift_demandeur_id' => (int) $demande->donnees['shift_demandeur'],
            'shift_cible_id' => (int) $demande->donnees['shift_cible'],
            'statut' => $statut,
            'accepte_par_collegue_le' => $accord,
            'applique_le' => $actuelle?->applique_le,
        ]);
    }

    /**
     * Approbation : applique l'échange. Toutes les vérifications passent avant la première écriture ; au moindre refus
     * une exception annule, côté noyau, le changement de statut. Les deux lignes de shift sont verrouillées (le moteur
     * ne verrouille que la ligne du demandeur, pas celle du collègue).
     */
    private function appliquer(DemandeVue $demande, ?object $actuelle): void
    {
        if ($actuelle === null) {
            throw $this->refus('shift_swap.error_unknown');
        }

        if ($actuelle->statut === Echanges::REFUSE_COLLEGUE) {
            throw $this->refus('shift_swap.error_refused_by_colleague');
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

        $this->inverser($mien, $cible, $collegueId, $demandeurId);

        DB::table(Echanges::TABLE)->where('demande_id', $demande->id)->update(['statut' => Statut::Approuvee->value, 'applique_le' => gmdate('Y-m-d H:i:s')]);
    }

    /**
     * Annulation d'un échange approuvé : les shifts sont rendus seulement s'ils sont encore dans l'état issu de
     * l'échange (règle de l'ancien bundle). Sinon, ou si le rendre créerait deux shifts le même jour, rien n'est écrit :
     * l'annulation passe quand même (le moteur n'a pas d'autre moyen de révoquer) et aucun message n'est possible ici.
     */
    private function restituer(DemandeVue $demande, ?object $actuelle): void
    {
        if ($actuelle === null) {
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

        $this->inverser($mien, $cible, $demandeurId, $collegueId);
    }

    /** Donne le premier shift à `$versPremier` et le second à `$versSecond`, puis annonce les deux écritures au noyau (après la transaction). */
    private function inverser(object $premier, object $second, int $versPremier, int $versSecond): void
    {
        $maintenant = gmdate('Y-m-d H:i:s');

        DB::table('shifts')->where('id', $premier->id)->update(['user_id' => $versPremier, 'updated_at' => $maintenant]);
        DB::table('shifts')->where('id', $second->id)->update(['user_id' => $versSecond, 'updated_at' => $maintenant]);

        foreach ([[$premier, $versPremier], [$second, $versSecond]] as [$shift, $utilisateurId]) {
            // Comme le noyau, après validation de la transaction : une application annulée n'annonce rien.
            DB::afterCommit(function () use ($shift, $utilisateurId): void {
                try {
                    Event::dispatch(new ShiftEnregistre((int) $shift->id, $utilisateurId, (int) $shift->store_id, false));
                } catch (Throwable) {
                    // L'erreur d'un écouteur ne défait jamais un échange déjà enregistré.
                }
            });
        }
    }

    /** @param  array<string, scalar>  $parametres */
    private function refus(string $cle, array $parametres = []): ValidationException
    {
        return ValidationException::withMessages(['action' => __($cle, $parametres)]);
    }
}
