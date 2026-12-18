<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Tests;

use CraftCms\Cms\Database\Migrations\Install;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Commerce\Tests\Support\DatabaseLock;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;
use Override;
use ReflectionProperty;

use function Orchestra\Testbench\default_skeleton_path;
use function Orchestra\Testbench\package_path;

class TestCase extends Orchestra
{
    use RefreshDatabase;
    use WithWorkbench;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        DatabaseLock::acquire();
    }

    #[Override]
    protected function setUp(): void
    {
        // Testbench's `#[UsesVendor]` attribute symlinks `vendor/` into its
        // temporary skeleton app too late — the skeleton app (and everything
        // resolved during its boot, e.g. Craft's plugin manifest lookup, which
        // reads `vendor/craftcms/plugins.php` relative to `app()->basePath()`)
        // is already created by the time that attribute's `beforeEach()` fires.
        // Create the symlink once, persistently, before the app exists at all.
        // The link is relative when the skeleton is inside the package (the Workbench app), so it
        // works wherever the package is checked out.
        $skeletonVendorPath = default_skeleton_path() . '/vendor';
        if (is_link($skeletonVendorPath) && !file_exists($skeletonVendorPath)) {
            unlink($skeletonVendorPath);
        }
        if (!is_link($skeletonVendorPath) && !is_dir($skeletonVendorPath)) {
            $target = dirname($skeletonVendorPath, 2) === package_path() ? '../vendor' : package_path('vendor');
            symlink($target, $skeletonVendorPath);
        }

        // Craft defaults to the Solo edition (max 1 user) when CRAFT_EDITION/`system.edition`
        // aren't set, which silently blocks `Elements::saveElement()` for any second user —
        // needed by tests that create their own customer/author fixtures. Must be set before
        // `Edition::get()`'s first call, since it caches its result for the rest of the request.
        putenv('CRAFT_EDITION=pro');

        // `Sites::setCurrentSite()` sets `$_SERVER['CRAFT_SITE']` as a side effect of resolving
        // the current site for a real request — a plain superglobal, not container-scoped state,
        // so it survives into the next test's fresh `Application`. `Yii2ServiceProvider::boot()`
        // eagerly builds the legacy `Craft::$app` bridge on every test (not just the first), and
        // that build happens before this test's own database transaction/install state is ready.
        // With `CRAFT_SITE` left over from a previous test's request, `_requestedSite()` takes a
        // branch that resolves the site by that env var instead of skipping straight to its
        // fallback logic — and at this early a point, that lookup can find nothing yet, which its
        // non-nullable return type turns into a hard `TypeError` instead of a graceful null. Clear
        // it before `parent::setUp()` boots the fresh application, since that's when it happens.
        unset($_SERVER['CRAFT_SITE'], $_SERVER['CRAFT_SITE_UPPER']);

        parent::setUp();

        $this->registerCmsFacadeAliases();

        // Craft's model factories (autoloaded from the CMS package's `database/Factories`) create
        // related models with `Model::factory()`, which needs to know where to find them.
        Factory::guessFactoryNamesUsing(
            fn(string $modelName) => 'CraftCms\\Cms\\Database\\Factories\\' . class_basename($modelName) . 'Factory'
        );

        config()->set('app.debug', true);

        // MySQL InnoDB fulltext indexes only see committed rows, so searches inside the test's
        // transaction would miss its own data. Fall back to LIKE, as the CMS tests do.
        if (DB::isMysql()) {
            app(Search::class)->useFullText = false;
        }

        app()->setLocale('en-US');
        app()->maintenanceMode()->deactivate();

        File::cleanDirectory(config_path('craft/project'));
        File::cleanDirectory(storage_path('runtime/compiled_classes'));
    }

    private function registerCmsFacadeAliases(): void
    {
        $cmsComposer = json_decode((string)file_get_contents(package_path('vendor/craftcms/cms/composer.json')), true);

        foreach ($cmsComposer['extra']['laravel']['aliases'] ?? [] as $alias => $class) {
            AliasLoader::getInstance()->alias($alias, $class);
        }
    }

    protected function connectionsToTransact(): array
    {
        // In-memory SQLite shares its connection with `db2`. Starting a second transaction on it would leave
        // tests two levels deep, where Laravel's test transaction manager never runs `afterCommit` callbacks.
        if (DB::connection('db2') === DB::connection()) {
            return [config('database.default')];
        }

        return [config('database.default'), 'db2'];
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        new ReflectionProperty(Element::class, 'sources')->setValue(null, []);
    }

    protected function refreshTestDatabase(): void
    {
        if (!RefreshDatabaseState::$migrated) {
            Context::forgetHidden('craft.info');
            Context::forgetHidden('craft.isInstalled');

            $this->artisan('db:wipe');

            $site = new Site([
                'name' => 'Craft test site',
                'handle' => 'defaultSite',
                'language' => 'en-US',
                'baseUrl' => 'https://localhost/',
                'primary' => true,
                'hasUrls' => true,
            ]);

            $craftMigration = new Install(
                username: 'craftcms',
                password: 'craftcms2018!!',
                email: 'support@craftcms.com',
                site: $site,
            )->silent();

            Cache::lock(\CraftCms\Cms\ProjectConfig\ProjectConfig::MUTEX_NAME)->forceRelease();

            $migrator = app(Migrator::class)->track('craft');
            $migrator->runMigration($craftMigration, 'up');
            $migrator->getRepository()->log('Install', 1);

            foreach ($migrator->getPendingMigrations() as $file) {
                $migrator->getRepository()->log($migrator->getMigrationName($file), 1);
            }

            // On a persistent database, `Plugins` loaded the previous run's `plugins` rows at boot, before
            // `db:wipe`, and would skip installing a plugin it still thinks is installed.
            app()->forgetInstance(\CraftCms\Cms\Plugin\Plugins::class);
            app(\CraftCms\Cms\Plugin\Plugins::class)->installPlugin('commerce');

            // Save `plugins.commerce` before the first test's transaction, which would roll it back.
            app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->saveModifiedConfigData();

            // `Plugins::installPlugin()` calls
            // `loadPlugins()` as its first line, which runs *before* Commerce has a row in the `plugins`
            // table yet, so it finds nothing to register and sets its internal `pluginsLoaded` flag to
            // `true`. Since `Plugins` is a container singleton, that flag then permanently short-circuits
            // every later `loadPlugins()` call for the rest of the test run, so Commerce's Laravel
            // `register()`/`boot()` (GQL argument handlers, widgets, permissions, CP nav, macros, event
            // listeners, etc.) never fire. Forgetting the singleton forces the next resolution to
            // re-scan the `plugins` table, which now has Commerce's row, and register it correctly.
            app()->forgetInstance(\CraftCms\Cms\Plugin\Plugins::class);
            app(\CraftCms\Cms\Plugin\Plugins::class)->loadPlugins();

            RefreshDatabaseState::$migrated = true;
        }

        $this->beginDatabaseTransaction();
    }

    #[Override]
    protected function defineEnvironment($app): void
    {
        File::cleanDirectory(config_path('craft/project'));
        File::cleanDirectory(storage_path('runtime/compiled_classes'));

        $app->useEnvironmentPath(__DIR__);
        $app->bootstrapWith([LoadEnvironmentVariables::class]);

        tap($app->make(ConfigRepository::class), function(ConfigRepository $config) {
            $config->set('auth.defaults.guard', 'craft');
            $config->set('auth.guards.craft', ['driver' => 'session', 'provider' => 'users']);
            $config->set('auth.providers.users.model', UserModel::class);

            // Laravel's password broker (activation/password-reset emails) hashes its tokens
            // with this key. It's never set via the environment in this suite, so without it
            // DatabaseTokenRepository's $hashKey constructor argument is null.
            $config->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));

            $connection = env('DB_CONNECTION', 'testing');
            $driver = $config->get("database.connections.{$connection}.driver");

            $config->set('database.default', $connection);
            $config->set("database.connections.{$connection}.database", env('DB_DATABASE', ':memory:'));
            $config->set("database.connections.{$connection}.host", env('DB_HOST', '127.0.0.1'));
            $config->set("database.connections.{$connection}.username", env('DB_USERNAME', 'root'));
            $config->set("database.connections.{$connection}.password", env('DB_PASSWORD', ''));
            $config->set("database.connections.{$connection}.charset", env('DB_CHARSET', in_array($driver, ['mysql', 'mariadb']) ? 'utf8mb4' : 'utf8'));
            $config->set("database.connections.{$connection}.collation", env('DB_COLLATION', in_array($driver, ['mysql', 'mariadb']) ? 'utf8mb4_unicode_ci' : 'utf8'));
            $config->set("database.connections.{$connection}.prefix", env('DB_PREFIX'));

            DB::setDefaultConnection($connection);
        });

        // A persistent database still has the previous run's Commerce install. Drop it before the
        // providers boot, or they load Commerce against tables `db:wipe` is about to remove.
        if (!RefreshDatabaseState::$migrated && DB::connection()->getDriverName() !== 'sqlite') {
            DB::purge();
            Schema::dropAllTables();
            Context::forgetHidden('craft.info');
            Context::forgetHidden('craft.isInstalled');
        }
    }
}
