<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Http;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Kintai\Bundles\ShiftSwap\Echanges;

/**
 * Accord du collègue à une proposition d'échange : liste de ce qui attend sa réponse, et accord. Seul le collègue désigné
 * peut accepter (revérifié en base, dans la transaction : un identifiant venu du client ne prouve rien). Son refus n'est
 * pas ici : le bundle ne peut pas appeler le moteur de demandes, le collègue refuse sur l'écran de la demande (refus délégué).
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
        $demandeId = (int) $request->route('demande');

        Echanges::accepter((int) $request->user()?->id, $demandeId);
        Echanges::notifierAccord($demandeId);

        return redirect()->route('bundle.shift-swap.index')->with('statut', __('shift_swap.accepted'));
    }
}
