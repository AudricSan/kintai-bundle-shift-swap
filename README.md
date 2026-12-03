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
- **Notifications** (révision 4) : le collègue est notifié à la soumission, à l'approbation, au refus et à l'annulation
  (`DestinatairesSupplementaires`, type du noyau « Demande qui me concerne », lien vers la demande). Un brouillon ne
  notifie personne : le collègue est donc prévenu à la **soumission**, pas à la création du brouillon. Le demandeur est
  notifié du refus du collègue par le noyau (refus de la demande) et de son accord par le bundle (`Notificateur`, type
  `shift-swap:reponse`, réglable dans les préférences ; l'accord n'est pas un changement de statut, le noyau n'envoie rien).
- **Accord du collègue** : page `/extensions/shift-swap/echanges` (entrée de menu « Échanges proposés ») avec le bouton
  Accepter (`POST /extensions/shift-swap/echanges/{demande}/accepter`) et un lien vers la demande pour la refuser. L'accord
  reste dans la table du bundle (`accepte_par_collegue_le`) : le moteur n'a pas d'état « accepté par le collègue ».
- **Refus du collègue** : refus délégué du moteur (`RefusDelegue`). Le collègue voit la demande dans `/demandes/{id}` (lien de
  sa notification ou de la page ci-dessus) et la refuse : la demande passe à `refusee`, comme pour un gérant, et le demandeur
  est notifié. Il ne peut jamais l'approuver ni l'annuler. Une seule réponse : après son accord, il ne peut plus refuser (et
  perd la vue de la demande ; le lien de ses notifications mène alors à ses notifications). Le bundle ne peut pas appeler le
  moteur : il n'y a donc plus de route « refuser » dans le bundle. L'état propre `refuse_collegue` n'existe plus ; la migration
  `…_000200_…` repasse à `en_attente` les lignes qui l'avaient (la demande y était toujours en attente).
- **Approbation** : refusée, avec message, si le collègue n'a pas accepté, si un des shifts a été supprimé, réaffecté, déplacé
  de magasin ou est passé, ou si l'échange créerait un conflit de jour ; aucune écriture n'a lieu (l'exception annule aussi le
  changement de statut du moteur). Sinon l'échange est écrit par le service `EcritureShifts` du noyau (voir ci-dessous).
- **Annulation d'un échange approuvé** : les shifts sont rendus seulement s'ils sont encore dans l'état issu de
  l'échange (et sans conflit de jour) ; sinon rien n'est écrit et l'annulation passe tout de même.
- **Bundle désactivé** : plus de type de demande ni de routes ; les shifts restent tels quels.

## Écriture des shifts

L'échange s'applique par `Kintai\Contract\Shifts\EcritureShifts` (deux `reassigner`) : droits de l'acteur, validation,
chevauchements, absences bloquantes, **journal d'activité** (`shift.updated`), **webhook** et événement `ShiftEnregistre` sont
ceux du noyau ; le bundle n'émet plus rien lui-même. L'acteur est celui qui décide, relu dans l'historique de la demande (le
moteur le trace avant d'appeler le hook). Les deux écritures sont dans la transaction du changement de statut : si la seconde
échoue, la première et le changement de statut sont annulés et l'erreur du noyau s'affiche sur l'écran de la demande.

## Limites connues

- **Droit requis** : celui qui approuve doit aussi avoir `shifts.update` sur le magasin (sinon : message clair, rien n'est
  écrit). À l'annulation d'un échange approuvé par quelqu'un qui n'a pas ce droit (le demandeur, par exemple), l'annulation
  passe mais les shifts ne sont pas rendus, sans message (le hook ne peut que lever) ; un gérant doit les replacer à la main.
- **Horaires qui se chevauchent** : deux shifts qui se chevauchent (même jour, 9h-17h contre 13h-21h) peuvent être proposés
  et acceptés, mais l'approbation échoue : la réassignation en deux temps heurte le chevauchement du noyau. `valider()` ne
  le détecte pas encore.
- **Annonces en cas d'annulation** : `ShiftWriter` émet `ShiftEnregistre` pendant la transaction ; si la seconde écriture
  échoue, le premier événement est déjà parti alors que l'écriture est annulée (comportement du noyau, hors du bundle). Les
  journaux et livraisons de webhook, eux, sont dans la transaction et annulés avec elle.
- Aucun message si l'annulation d'un échange approuvé ne peut pas rendre les shifts (le hook ne peut que lever).
- Hors périmètre : dépôt par un gérant avec application d'emblée, API REST, widgets et statistiques.

## Permissions

`shift_swap.request` (proposer un échange), `shift_swap.approve` (approuver, par magasin), `shift_swap.view` (voir et
accepter les échanges qu'un collègue propose). L'application d'un échange exige en plus `shifts.update` du noyau pour celui
qui approuve. À l'activation seul le rôle propriétaire les reçoit : les autres rôles se
règlent dans l'écran des rôles.

## Données

Table `shift_swap_echanges` (migration `shift_swap_create_tables`) : `demande_id` (unique), `store_id`, `demandeur_id`,
`collegue_id`, `shift_demandeur_id`, `shift_cible_id`, `statut`, `accepte_par_collegue_le`, `applique_le`. Pas de clé
étrangère : les tables du noyau ne sont pas la propriété du bundle.

Contrat : `contrat` 1, `contrat_revision` 4, noyau 0.0.1 au minimum. Le bundle ne dépend que de `Kintai\Contract` et de la
bibliothèque Illuminate de l'application : il n'importe rien de `App\`.

## Installation

Poser le dossier dans celui des bundles de l'application (`storage/bundles/shift-swap`), puis, pour une organisation :
`php artisan kintai:bundles:activate shift-swap <organisation>`.

## Tests

```bash
../kintai-app/vendor/bin/phpunit      # ou KINTAI_APP_PATH=... pour un autre emplacement de l'application
```

Les tests du bundle tournent dans un mini-conteneur (SQLite en mémoire, tables `shifts`, `users`, `store_user`,
`demande_evenements` du noyau reproduites, doubles de `EcritureShifts` et de `Notificateur`). L'intégration complète (moteur, activation par organisation, routes, écrans) se teste dans l'application ; ce parcours
n'est pas encore versionné dans le noyau (vérifié par un test jetable, voir la livraison du jalon 7.5). Le bundle ne tourne que
avec un noyau qui a la révision 4 du contrat (branche `core/contrat-revision-4`).
