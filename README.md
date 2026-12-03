# kintai-bundle-shift-swap

Bundle officiel **échanges de shifts** de Kintai (slug `shift-swap`) : un employé propose d'échanger l'un de ses shifts
contre celui d'un collègue du même magasin ; le collègue accepte ou refuse, puis le gérant approuve ; l'échange est
alors appliqué sur le planning.

## Fonctionnement

- **Demande** : un type de demande du moteur du noyau (`shift-swap.echange`, champs `shift_demandeur`, `shift_cible`,
  `motif`). Dépôt, soumission, approbation, historique, notifications au gérant et écrans sont ceux du moteur (`/demandes`).
- **Règles côté serveur** (`valider()`) : les deux shifts existent et sont du magasin de la demande ; le premier est
  celui du demandeur ; le collègue (propriétaire du second) est affecté au magasin ; aucun shift passé ; aucun shift
  déjà dans un autre échange en attente ou approuvé ; aucun conflit de jour (deux shifts le même jour) après l'échange.
- **Accord du collègue** : page `/extensions/shift-swap/echanges` (entrée de menu « Échanges proposés ») avec les
  boutons Accepter / Refuser (`POST /extensions/shift-swap/echanges/{demande}/accepter|refuser`). Le moteur ne montre
  pas la demande au collègue et un type ne peut pas y ajouter d'actions : ces routes sont celles du bundle.
- **Refus du collègue** : état propre au bundle (`shift_swap_echanges.statut = refuse_collegue`). La demande reste
  `en_attente` dans le moteur (seul le moteur change un statut, et `refuser()` exige la permission d'approbation) ; le
  gérant ne peut pas l'approuver, le demandeur l'annule par le moteur.
- **Approbation** : refusée, avec message, si le collègue n'a pas accepté ou a refusé, si un des shifts a été supprimé,
  réaffecté, déplacé de magasin ou est passé, ou si l'échange créerait un conflit de jour ; aucune écriture n'a lieu
  (l'exception annule aussi le changement de statut du moteur). Sinon `user_id` des deux shifts est inversé dans la
  transaction du changement de statut.
- **Annulation d'un échange approuvé** : les shifts sont rendus seulement s'ils sont encore dans l'état issu de
  l'échange (et sans conflit de jour) ; sinon rien n'est écrit et l'annulation passe tout de même.
- **Bundle désactivé** : plus de type de demande ni de routes ; les shifts restent tels quels.

## Écriture des shifts : ce qui est contourné

L'inversion s'écrit **directement dans la table `shifts`** (le contrat n'offre pas d'opération de remplacement). Le
bundle émet `Kintai\Contract\Evenements\ShiftEnregistre` pour chaque shift (modification, après validation de la
transaction), mais le **journal d'activité** et le **webhook `shift.updated`** du noyau, qui vivent dans son point
d'écriture des shifts, sont **contournés** : l'échange apparaît dans l'historique de la demande, pas dans le journal des shifts.

## Limites connues

- **Le collègue n'est pas notifié** : le contrat n'offre aucun canal de notification à un bundle (le noyau notifie le
  demandeur et les approbateurs, pas un tiers). Le collègue voit la proposition dans la page ci-dessus (menu) seulement.
- Aucun message si l'annulation d'un échange approuvé ne peut pas rendre les shifts (le hook ne peut que lever).
- Hors périmètre : dépôt par un gérant avec application d'emblée, API REST, widgets et statistiques.

## Permissions

`shift_swap.request` (proposer un échange), `shift_swap.approve` (approuver, par magasin), `shift_swap.view` (voir et
traiter les échanges qu'un collègue propose). À l'activation seul le rôle propriétaire les reçoit : les autres rôles se
règlent dans l'écran des rôles.

## Données

Table `shift_swap_echanges` (migration `shift_swap_create_tables`) : `demande_id` (unique), `store_id`, `demandeur_id`,
`collegue_id`, `shift_demandeur_id`, `shift_cible_id`, `statut`, `accepte_par_collegue_le`, `applique_le`. Pas de clé
étrangère : les tables du noyau ne sont pas la propriété du bundle.

Contrat : `contrat` 1, `contrat_revision` 3, noyau 0.0.1 au minimum. Le bundle ne dépend que de `Kintai\Contract` et de la
bibliothèque Illuminate de l'application : il n'importe rien de `App\`.

## Installation

Poser le dossier dans celui des bundles de l'application (`storage/bundles/shift-swap`), puis, pour une organisation :
`php artisan kintai:bundles:activate shift-swap <organisation>`.

## Tests

```bash
../kintai-app/vendor/bin/phpunit      # ou KINTAI_APP_PATH=... pour un autre emplacement de l'application
```

Les tests du bundle tournent dans un mini-conteneur (SQLite en mémoire, tables `shifts`, `users`, `store_user` du noyau
reproduites). L'intégration complète (moteur, activation par organisation, routes, écrans) se teste dans l'application ; ce parcours
n'est pas encore versionné dans le noyau (vérifié par un test jetable, voir la livraison du jalon 7.5).
