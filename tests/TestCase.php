<?php

declare(strict_types=1);

namespace Kintai\Bundles\ShiftSwap\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Kintai\Contract\Evenements\ShiftEnregistre;
use Kintai\Contract\Notifications\Notificateur;
use Kintai\Contract\Shifts\EcritureShifts;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Mini-conteneur Illuminate : traducteur (langues du bundle), répartiteur d'événements et base SQLite en mémoire avec
 * les migrations du bundle, plus les tables `shifts`, `users` et `store_user` du noyau (reproduites ici, avec leurs colonnes
 * réelles) : le bundle y lit et y écrit sans que l'application complète soit chargée.
 */
abstract class TestCase extends BaseTestCase
{
    protected Capsule $capsule;

    /** @var list<ShiftEnregistre> événements émis par le bundle pendant le test (il n'en émet plus : c'est le service du noyau) */
    protected array $evenements = [];

    /** Faux service d'écriture de shifts du noyau (révision 4), lié dans le conteneur. */
    protected FausseEcritureShifts $ecriture;

    /** Faux service de notification du noyau (révision 4), lié dans le conteneur. */
    protected FauxNotificateur $notificateur;

    protected function setUp(): void
    {
        parent::setUp();

        $conteneur = new Application;
        Container::setInstance($conteneur);

        $chargeur = new FileLoader(new Filesystem, dirname(__DIR__).'/lang');
        $chargeur->addJsonPath(dirname(__DIR__).'/lang');
        $conteneur->instance('translator', new Translator($chargeur, 'fr'));

        // `ValidationException::withMessages` s'appuie sur la fabrique de validateurs du conteneur.
        $conteneur->instance('validator', new ValidationFactory($conteneur->make('translator'), $conteneur));

        $this->capsule = new Capsule($conteneur);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $conteneur->instance('db', $this->capsule->getDatabaseManager());
        // Sans gestionnaire de transactions, `DB::afterCommit` (émission des événements après validation) lèverait une erreur.
        $conteneur->instance('db.transactions', new DatabaseTransactionsManager);
        $conteneur->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());

        $this->evenements = [];
        $evenements = new Dispatcher($conteneur);
        $evenements->listen(ShiftEnregistre::class, function (ShiftEnregistre $evenement): void {
            $this->evenements[] = $evenement;
        });
        $conteneur->instance('events', $evenements);

        $this->ecriture = new FausseEcritureShifts;
        $this->notificateur = new FauxNotificateur;
        $conteneur->instance(EcritureShifts::class, $this->ecriture);
        $conteneur->instance(Notificateur::class, $this->notificateur);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($conteneur);

        $this->tablesDuNoyau();

        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    protected function langue(string $code): void
    {
        Container::getInstance()->make('translator')->setLocale($code);
    }

    /** Colonnes du noyau (database/migrations/tenant : shifts, users, store_user) utiles au bundle. */
    private function tablesDuNoyau(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('shift_type_id')->nullable();
            $table->dateTime('debut_utc');
            $table->dateTime('fin_utc');
            $table->date('date_locale');
            $table->unsignedSmallInteger('pause_minutes')->default(0);
            $table->unsignedInteger('duree_minutes');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
        });

        // Historique des demandes : le moteur y écrit chaque changement (acteur compris) avant d'appeler le hook du type.
        Schema::create('demande_evenements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('demande_id');
            $table->unsignedBigInteger('acteur_id')->nullable();
            $table->string('de_statut', 20)->nullable();
            $table->string('vers_statut', 20);
        });

        Schema::create('store_user', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('actif')->default(true);
        });
    }

    protected function affecter(int $userId, int $storeId, bool $actif = true): void
    {
        DB::table('store_user')->insert(['store_id' => $storeId, 'user_id' => $userId, 'actif' => $actif]);
    }

    /** Crée un shift de 09h à 17h UTC le jour donné et renvoie son identifiant. */
    protected function shift(int $userId, int $storeId, string $date, ?string $supprimeLe = null): int
    {
        return (int) DB::table('shifts')->insertGetId([
            'store_id' => $storeId,
            'user_id' => $userId,
            'debut_utc' => $date.' 09:00:00',
            'fin_utc' => $date.' 17:00:00',
            'date_locale' => $date,
            'duree_minutes' => 480,
            'deleted_at' => $supprimeLe,
        ]);
    }

    /** Ce que fait le moteur avant le hook : trace le changement avec son acteur. */
    protected function tracer(int $demandeId, int $acteurId, string $vers): void
    {
        DB::table('demande_evenements')->insert(['demande_id' => $demandeId, 'acteur_id' => $acteurId, 'vers_statut' => $vers]);
    }

    protected function proprietaire(int $shiftId): int
    {
        return (int) DB::table('shifts')->where('id', $shiftId)->value('user_id');
    }
}
