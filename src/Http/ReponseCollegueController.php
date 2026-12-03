<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Http;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Kintai\Bundles\ShiftSwap\Echanges;

/**
 * Réponse du collègue à une proposition d'échange : liste de ce qui attend sa réponse, accord, refus. Seul le collègue
 * désigné peut répondre (revérifié en base, dans la transaction : un identifiant venu du client ne prouve rien).
 * Un refus est un état propre au bundle ; la demande reste « en attente » dans le moteur, que le demandeur peut annuler.
 */
final class ReponseCollegueController
{
    public function __construct(private readonly Factory $vues) {}

    public function index(Request $request): View
    {
        return $this->vues->first(['shift-swap::echanges'], ['echanges' => Echanges::enAttenteDe((int) $request->user()?->id)]);
    }

    public function accepter(Request $request): RedirectResponse
    {
        Echanges::repondre((int) $request->user()?->id, (int) $request->route('demande'), true);

        return redirect()->route('bundle.shift-swap.index')->with('statut', __('shift_swap.accepted'));
    }

    public function refuser(Request $request): RedirectResponse
    {
        Echanges::repondre((int) $request->user()?->id, (int) $request->route('demande'), false);

        return redirect()->route('bundle.shift-swap.index')->with('statut', __('shift_swap.refused'));
    }
}
