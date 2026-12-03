<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap;

use Kintai\Contract\Bundle;
use Kintai\Contract\Navigation;

/**
 * Bundle officiel « échanges de shifts » : un type de demande (échange d'un shift contre celui d'un collègue du même
 * magasin, accord du collègue puis approbation du gérant), une route pour l'accord du collègue et un type de notification.
 * Il ne dépend que du contrat du noyau (`Kintai\Contract`, révision 4) : le cycle de vie des demandes est celui du moteur
 * de demandes du noyau, qui porte aussi le refus du collègue et l'écriture des shifts.
 */
final class ShiftSwapBundle extends Bundle
{
    public function routes(): string
    {
        return 'routes.php';
    }

    public function vues(): string
    {
        return 'resources/views';
    }

    public function langues(): string
    {
        return 'lang';
    }

    public function migrations(): string
    {
        return 'database/migrations';
    }

    /**
     * `request` : proposer un échange ; `approve` : approuver ceux de son périmètre (l'application de l'échange exige en
     * plus `shifts.update` du noyau sur le magasin) ; `view` : voir les échanges qu'un collègue propose et les accepter.
     *
     * @return array<string, list<string>>
     */
    public function permissions(): array
    {
        return ['shift_swap' => ['request', 'approve', 'view']];
    }

    /** @return list<Navigation> */
    public function navigation(): array
    {
        return [new Navigation('shift_swap.nav', 'index', 'shift_swap.view', 70)];
    }

    public function typesDeDemande(): array
    {
        return [new TypeEchange];
    }

    public function typesNotification(): array
    {
        return [new TypeReponse];
    }
}
