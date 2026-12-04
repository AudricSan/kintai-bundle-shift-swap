<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Kintai\Bundles\ShiftSwap\ShiftSwapBundle;
use Kintai\Bundles\ShiftSwap\TypeEchange;
use Kintai\Contract\Bundle;
use Kintai\Contract\Demandes\TypeDeDemande;
use Kintai\Contract\Manifest;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Le bundle respecte le contrat : manifeste valide, rien de l'application importé, langues alignées, déclarations conformes. */
final class BundleTest extends BaseTestCase
{
    private const RACINE = __DIR__.'/..';

    public function test_le_manifeste_est_valide_et_compatible(): void
    {
        $manifest = Manifest::fromFile(self::RACINE.'/bundle.json');

        $this->assertSame('shift-swap', $manifest->slug);
        $this->assertSame('officiel', $manifest->confiance);
        $this->assertSame('0.1.0', $manifest->version);
        $this->assertSame(1, $manifest->contrat);
        $this->assertSame(6, $manifest->contratRevision, 'le bundle s\'appuie sur la révision 6 (refus délégué, notifications, écriture de shifts, échange atomique)');
        $this->assertSame(ShiftSwapBundle::class, $manifest->classe);
        $this->assertNull($manifest->compatibleAvec('0.0.1'));
    }

    public function test_le_bundle_ne_depend_que_du_contrat_et_de_la_bibliotheque_illuminate(): void
    {
        $fichiers = [self::RACINE.'/routes.php', ...glob(self::RACINE.'/database/migrations/*.php') ?: [], ...glob(self::RACINE.'/resources/views/*.blade.php') ?: []];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::RACINE.'/src')) as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php') {
                $fichiers[] = $fichier->getPathname();
            }
        }

        foreach ($fichiers as $fichier) {
            $contenu = (string) file_get_contents($fichier);
            $this->assertDoesNotMatchRegularExpression('/^use App\\\\/m', $contenu, $fichier);
            $this->assertStringNotContainsString('App\\', str_replace('Kintai\\Bundles\\ShiftSwap\\', '', $contenu), $fichier);
            $this->assertDoesNotMatchRegularExpression('/style\s*=|onclick\s*=/i', $contenu, $fichier);
        }
    }

    public function test_les_declarations_sont_conformes(): void
    {
        $bundle = new ShiftSwapBundle;

        $this->assertSame(['shift_swap' => ['request', 'approve', 'view']], $bundle->permissions());
        $this->assertCount(1, $bundle->typesDeDemande());
        $this->assertInstanceOf(TypeEchange::class, $bundle->typesDeDemande()[0]);
        $this->assertInstanceOf(TypeDeDemande::class, $bundle->typesDeDemande()[0]);
        $this->assertSame('echange', $bundle->typesDeDemande()[0]->cle());

        // Les permissions du type et de la navigation sont celles que le bundle déclare.
        $cles = array_map(fn (string $action): string => 'shift_swap.'.$action, $bundle->permissions()['shift_swap']);
        $type = $bundle->typesDeDemande()[0];
        $this->assertContains($type->permissionDemander(), $cles);
        $this->assertContains($type->permissionApprouver(), $cles);
        $this->assertContains($bundle->navigation()[0]->permission, $cles);

        // Rien d'autre que ce que le bundle apporte : aucun fournisseur, tâche, écouteur ni section.
        $types = $bundle->typesNotification();
        $this->assertCount(1, $types);
        $this->assertSame('reponse', $types[0]->cle());
        $this->assertSame('shift_swap.notif_type', $types[0]->libelle());
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $types[0]->cle());

        $this->assertSame([], $bundle->fournisseursAbsences());
        $this->assertSame([], $bundle->fournisseursPointages());
        $this->assertSame([], $bundle->fournisseursVentes());
        $this->assertSame([], $bundle->tachesCron());
        $this->assertSame([], $bundle->sectionsProfil());
        $this->assertSame([], $bundle->fonctionsMagasin());
        $this->assertSame([], $bundle->widgets());
        $this->assertSame([], $bundle->ecouteurs());
        $this->assertSame([], $bundle->evenementsWebhook());
        $this->assertNull($bundle->routesApi());
        $this->assertInstanceOf(Bundle::class, $bundle);
    }

    public function test_les_trois_langues_ont_les_memes_cles_et_les_memes_parametres(): void
    {
        $fr = $this->langue('fr');

        foreach (['en', 'ja'] as $code) {
            $autre = $this->langue($code);
            $this->assertSame(array_keys($fr), array_keys($autre), "clés de {$code}");

            foreach ($fr as $cle => $texte) {
                preg_match_all('/:[a-z]+/', $texte, $attendus);
                preg_match_all('/:[a-z]+/', $autre[$cle], $obtenus);
                $this->assertEqualsCanonicalizing(array_unique($attendus[0]), array_unique($obtenus[0]), "paramètres de {$cle} en {$code}");
                $this->assertNotSame('', trim($autre[$cle]), "{$cle} vide en {$code}");
            }
        }
    }

    public function test_toute_cle_utilisee_existe(): void
    {
        $fr = $this->langue('fr');
        $sources = [...glob(self::RACINE.'/src/*.php') ?: [], ...glob(self::RACINE.'/src/Http/*.php') ?: [], ...glob(self::RACINE.'/resources/views/*.blade.php') ?: []];

        foreach ($sources as $source) {
            preg_match_all("/'(shift_swap\\.[a-z_]+|permissions\\.category\\.shift_swap)'/", (string) file_get_contents($source), $trouvees);

            foreach ($trouvees[1] as $cle) {
                // Les permissions (shift_swap.request...) ne sont pas des clés de langue.
                if (in_array($cle, ['shift_swap.request', 'shift_swap.approve', 'shift_swap.view'], true)) {
                    continue;
                }

                $this->assertArrayHasKey($cle, $fr, "{$cle} utilisée dans ".basename($source));
            }
        }

        $this->assertArrayHasKey('permissions.category.shift_swap', $fr);
    }

    /** @return array<string, string> */
    private function langue(string $code): array
    {
        /** @var array<string, string> $textes */
        $textes = json_decode((string) file_get_contents(self::RACINE."/lang/{$code}.json"), true, flags: JSON_THROW_ON_ERROR);

        return $textes;
    }
}
