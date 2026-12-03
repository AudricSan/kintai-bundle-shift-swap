<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap;

use Kintai\Contract\Notifications\TypeDeNotification;

/** Type de notification « réponse du collègue » (identifiant global `shift-swap:reponse`) : réglable dans les préférences de l'utilisateur. */
final class TypeReponse implements TypeDeNotification
{
    public function cle(): string
    {
        return 'reponse';
    }

    public function libelle(): string
    {
        return 'shift_swap.notif_type';
    }
}
