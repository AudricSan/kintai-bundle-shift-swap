<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Kintai\Contract\Notifications\Notificateur;
use RuntimeException;

/** Double du service de notification du noyau : garde les envois, et peut tomber en panne. */
final class FauxNotificateur implements Notificateur
{
    /** @var list<array{destinataires: list<int>, type: string, titre: string, params: array<string, scalar|null>, chemin: string}> */
    public array $envois = [];

    public bool $enPanne = false;

    public function envoyer(array $destinataires, string $type, string $titre, array $params, string $chemin): int
    {
        if ($this->enPanne) {
            throw new RuntimeException('panne');
        }

        $this->envois[] = compact('destinataires', 'type', 'titre', 'params', 'chemin');

        return count($destinataires);
    }
}
