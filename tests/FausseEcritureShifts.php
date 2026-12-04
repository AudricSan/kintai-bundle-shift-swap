<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Illuminate\Support\Facades\DB;
use Kintai\Contract\Shifts\EcritureRefusee;
use Kintai\Contract\Shifts\EcritureShifts;
use LogicException;

/**
 * Double du service du noyau : enregistre les appels `reassigner` et `echanger`, met `user_id` à jour comme lui (et refuse un
 * chevauchement d'horaires avec un autre shift du destinataire, évalué sur l'état final pour `echanger`) et peut échouer à
 * l'appel numéro N, faire échouer `echanger`, ou refuser l'acteur.
 */
final class FausseEcritureShifts implements EcritureShifts
{
    /** @var list<array{int, int, int}> acteur, shift, destinataire */
    public array $appels = [];

    /** @var list<array{int, int, int}> acteur, shift A, shift B (appels à `echanger`) */
    public array $echanges = [];

    /** `echanger` lève une erreur de validation (rien n'est écrit). */
    public bool $echecEchange = false;

    /** Numéro (à partir de 1) de l'appel qui lève une erreur de validation ; null : aucun. */
    public ?int $echecAuAppel = null;

    /** L'acteur n'a pas le droit d'écrire les shifts. */
    public bool $nonAutorise = false;

    public function creer(int $acteurId, array $donnees): int
    {
        throw new LogicException('Non utilisé par le bundle.');
    }

    public function modifier(int $acteurId, int $shiftId, array $donnees): void
    {
        throw new LogicException('Non utilisé par le bundle.');
    }

    public function reassigner(int $acteurId, int $shiftId, int $utilisateurId): void
    {
        $this->appels[] = [$acteurId, $shiftId, $utilisateurId];

        if ($this->nonAutorise) {
            throw new EcritureRefusee('Écriture non autorisée.', [], true);
        }

        $shift = DB::table('shifts')->where('id', $shiftId)->first();

        if ($this->echecAuAppel === count($this->appels) || $this->chevauche($shift, $utilisateurId, $shiftId)) {
            throw new EcritureRefusee('Chevauchement.', ['chevauchement' => 'Ce shift chevauche un autre shift de l\'employé.']);
        }

        DB::table('shifts')->where('id', $shiftId)->update(['user_id' => $utilisateurId]);
    }

    public function echanger(int $acteurId, int $shiftIdA, int $shiftIdB): void
    {
        $this->echanges[] = [$acteurId, $shiftIdA, $shiftIdB];

        if ($this->nonAutorise) {
            throw new EcritureRefusee('Écriture non autorisée.', [], true);
        }

        $a = DB::table('shifts')->where('id', $shiftIdA)->first();
        $b = DB::table('shifts')->where('id', $shiftIdB)->first();

        // Comme le noyau : tout ou rien, chevauchement évalué sur l'état final (A chez l'employé de B et inversement).
        if ($this->echecEchange || $a->user_id === $b->user_id
            || $this->chevauche($a, (int) $b->user_id, $shiftIdA, $shiftIdB) || $this->chevauche($b, (int) $a->user_id, $shiftIdA, $shiftIdB)) {
            throw new EcritureRefusee('Chevauchement.', ['chevauchement' => 'Ce shift chevauche un autre shift de l\'employé.']);
        }

        DB::transaction(function () use ($a, $b, $shiftIdA, $shiftIdB): void {
            DB::table('shifts')->where('id', $shiftIdA)->update(['user_id' => $b->user_id]);
            DB::table('shifts')->where('id', $shiftIdB)->update(['user_id' => $a->user_id]);
        });
    }

    public function supprimer(int $acteurId, int $shiftId): void
    {
        throw new LogicException('Non utilisé par le bundle.');
    }

    private function chevauche(object $shift, int $utilisateurId, int $shiftId, ?int $autreShiftId = null): bool
    {
        return DB::table('shifts')->where('user_id', $utilisateurId)->where('id', '!=', $shiftId)->where('id', '!=', $autreShiftId ?? $shiftId)->whereNull('deleted_at')
            ->where('debut_utc', '<', $shift->fin_utc)->where('fin_utc', '>', $shift->debut_utc)->exists();
    }
}
