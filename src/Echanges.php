<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Contract\Demandes\Statut;

/**
 * Accès à la table `shift_swap_echanges` et règles de lecture des shifts (table `shifts` du noyau, lue et écrite par
 * requêtes : le bundle n'importe rien de l'application). Partagé par le type de demande et par l'accord du collègue.
 */
final class Echanges
{
    public const TABLE = 'shift_swap_echanges';

    /** Statut propre au bundle : le collègue a refusé, la demande reste `en_attente` dans le moteur. */
    public const REFUSE_COLLEGUE = 'refuse_collegue';

    /** Statuts d'un échange qui « tiennent » ses deux shifts : aucune autre demande ne peut les reprendre. */
    public const STATUTS_ACTIFS = [Statut::EnAttente->value, Statut::Approuvee->value];

    /**
     * Les shifts demandés, non supprimés, indexés par identifiant (verrouillés pour écriture si `$verrou`).
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    public static function shifts(array $ids, bool $verrou = false): array
    {
        $requete = DB::table('shifts')->whereIn('id', $ids)->whereNull('deleted_at');

        if ($verrou) {
            $requete->lockForUpdate();
        }

        $trouves = [];

        foreach ($requete->get() as $shift) {
            $trouves[(int) $shift->id] = $shift;
        }

        return $trouves;
    }

    /** Le shift a commencé (instants stockés en UTC). */
    public static function estPasse(object $shift): bool
    {
        return (string) $shift->debut_utc <= gmdate('Y-m-d H:i:s');
    }

    /**
     * Premier jour (`Y-m-d`) où `$utilisateurId`, une fois le shift `$recu` reçu, aurait un autre shift que ceux de
     * l'échange (`$ignores`) ; null s'il n'y a pas de conflit.
     *
     * @param  list<int>  $ignores
     */
    public static function conflitDeJour(int $utilisateurId, object $recu, array $ignores): ?string
    {
        $existe = DB::table('shifts')
            ->where('user_id', $utilisateurId)
            ->where('date_locale', $recu->date_locale)
            ->whereNull('deleted_at')
            ->whereNotIn('id', $ignores)
            ->exists();

        return $existe ? (string) $recu->date_locale : null;
    }

    /**
     * Enregistre la réponse du collègue (accord ou refus). Vérifie, sur la ligne verrouillée : que l'utilisateur est bien
     * le collègue désigné, que l'échange attend encore sa réponse (demande en attente, ni acceptée, ni refusée).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function repondre(int $utilisateurId, int $demandeId, bool $accepte): void
    {
        DB::transaction(function () use ($utilisateurId, $demandeId, $accepte): void {
            $ligne = DB::table(self::TABLE)->where('demande_id', $demandeId)->lockForUpdate()->first();

            // Un tiers n'apprend pas si l'échange existe : même refus qu'un échange qui ne le concerne pas.
            if ($ligne === null || (int) $ligne->collegue_id !== $utilisateurId) {
                throw new AuthorizationException;
            }

            if ($ligne->statut !== Statut::EnAttente->value || $ligne->accepte_par_collegue_le !== null) {
                throw ValidationException::withMessages(['reponse' => __('shift_swap.error_not_pending')]);
            }

            // Mise à jour conditionnelle : deux réponses simultanées, une seule passe.
            $touchees = DB::table(self::TABLE)
                ->where('demande_id', $demandeId)
                ->where('statut', Statut::EnAttente->value)
                ->whereNull('accepte_par_collegue_le')
                ->update($accepte ? ['accepte_par_collegue_le' => gmdate('Y-m-d H:i:s')] : ['statut' => self::REFUSE_COLLEGUE]);

            if ($touchees !== 1) {
                throw ValidationException::withMessages(['reponse' => __('shift_swap.error_not_pending')]);
            }
        });
    }

    /**
     * Échanges qui attendent la réponse de ce collègue, avec les dates des deux shifts et le nom du demandeur.
     *
     * @return list<object{demande_id: int, demandeur: string, date_demandeur: string, date_cible: string}>
     */
    public static function enAttenteDe(int $collegueId): array
    {
        $lignes = DB::table(self::TABLE.' as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.demandeur_id')
            ->leftJoin('shifts as sd', 'sd.id', '=', 'e.shift_demandeur_id')
            ->leftJoin('shifts as sc', 'sc.id', '=', 'e.shift_cible_id')
            ->where('e.collegue_id', $collegueId)
            ->where('e.statut', Statut::EnAttente->value)
            ->whereNull('e.accepte_par_collegue_le')
            ->orderBy('e.demande_id')
            ->get(['e.demande_id', 'u.nom as demandeur', 'sd.date_locale as date_demandeur', 'sc.date_locale as date_cible']);

        $resultat = [];

        foreach ($lignes as $ligne) {
            $resultat[] = (object) [
                'demande_id' => (int) $ligne->demande_id,
                'demandeur' => (string) ($ligne->demandeur ?? ''),
                'date_demandeur' => (string) ($ligne->date_demandeur ?? ''),
                'date_cible' => (string) ($ligne->date_cible ?? ''),
            ];
        }

        return $resultat;
    }
}
