<?php

declare(strict_types=1);

/*
 * Les tests du bundle s'appuient sur le contrat du noyau (Kintai\Contract) et sur Illuminate, qui vivent dans
 * l'application hôte : KINTAI_APP_PATH, ou ../Kintai-app à côté du dépôt. L'intégration complète (activation
 * par organisation, moteur de demandes, planning) est testée dans l'application (tests/Feature/Demandes).
 */

$application = getenv('KINTAI_APP_PATH') ?: dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'Kintai-app';
$autoload = $application.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

if (! is_file($autoload)) {
    fwrite(STDERR, "Application Kintai introuvable ({$application}) : définir KINTAI_APP_PATH.\n");
    exit(1);
}

require $autoload;

spl_autoload_register(static function (string $classe): void {
    foreach (['Kintai\\Bundles\\ShiftSwap\\Tests\\' => __DIR__, 'Kintai\\Bundles\\ShiftSwap\\' => dirname(__DIR__).'/src'] as $prefixe => $dossier) {
        if (str_starts_with($classe, $prefixe)) {
            $fichier = $dossier.'/'.str_replace('\\', '/', substr($classe, strlen($prefixe))).'.php';

            if (is_file($fichier)) {
                require $fichier;
            }

            return;
        }
    }
});
