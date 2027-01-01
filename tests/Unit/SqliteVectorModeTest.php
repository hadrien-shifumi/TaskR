<?php

namespace Tests\Unit;

use App\Models\KnowledgePage;
use App\Support\SqliteVectorMode;
use SqliteVector\Laravel\AsVector;
use Tests\TestCase;

class SqliteVectorModeTest extends TestCase
{
    protected function tearDown(): void
    {
        config()->set('sqlite-vector.extension_path', null);
        config()->set('sqlite-vector.preloaded', false);

        $this->setPreloadedEnv(null);

        parent::tearDown();
    }

    public function test_sqlite_vector_mode_is_opt_in(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.driver', 'sqlite');
        config()->set('sqlite-vector.extension_path', null);
        config()->set('sqlite-vector.preloaded', false);

        $this->assertFalse(SqliteVectorMode::enabled());
        $this->assertSame('array', (new KnowledgePage)->getCasts()['embedding']);
    }

    public function test_configured_sqlite_vector_mode_uses_the_package_cast(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.driver', 'sqlite');
        config()->set('sqlite-vector.extension_path', '/tmp/vector.so');

        $this->assertTrue(SqliteVectorMode::enabled());
        $this->assertTrue(SqliteVectorMode::downloaded());
        $this->assertSame(AsVector::class, (new KnowledgePage)->getCasts()['embedding']);
    }

    public function test_the_preloaded_engine_enables_the_sqlite_vector_mode(): void
    {
        // The image's mode: no binary to load, the module already registered
        // the engine on every SQLite connection of the process.
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.driver', 'sqlite');
        config()->set('sqlite-vector.preloaded', true);
        config()->set('sqlite-vector.extension_path', null);

        $this->assertTrue(SqliteVectorMode::enabled());
        $this->assertTrue(SqliteVectorMode::preloaded());
        $this->assertFalse(SqliteVectorMode::downloaded());
        $this->assertSame(AsVector::class, (new KnowledgePage)->getCasts()['embedding']);
    }

    public function test_sqlite_vector_mode_is_not_enabled_for_postgresql(): void
    {
        // pgvector ranks on PostgreSQL, whatever engine the process carries.
        foreach (['/tmp/vector.so', null] as $extensionPath) {
            config()->set('database.default', 'pgsql');
            config()->set('database.connections.pgsql.driver', 'pgsql');
            config()->set('sqlite-vector.extension_path', $extensionPath);
            config()->set('sqlite-vector.preloaded', true);

            $this->assertFalse(SqliteVectorMode::enabled());
            $this->assertSame('array', (new KnowledgePage)->getCasts()['embedding']);
        }
    }

    public function test_the_preloaded_flag_counts_only_when_the_module_is_loaded(): void
    {
        // A flag set outside the image — a deployment that disabled the
        // module, a .env copied by hand — must not switch the mode on: with
        // no module, a SQLite connection has no vector function and the
        // native path would fail instead of falling back to PHP.
        $this->assertSame(extension_loaded('sqlite_vector_auto'), $this->loadVectorConfig('1')['preloaded']);

        foreach ([null, '', '0'] as $flag) {
            $this->assertFalse($this->loadVectorConfig($flag)['preloaded']);
        }

        $this->assertArrayHasKey('extension_path', $this->loadVectorConfig('1'));
    }

    /**
     * The published configuration, evaluated under the given
     * SQLITE_VECTOR_PRELOADED value (null: unset).
     *
     * @return array{extension_path: ?string, preloaded: bool}
     */
    private function loadVectorConfig(?string $flag): array
    {
        $this->setPreloadedEnv($flag);

        /** @var array{extension_path: ?string, preloaded: bool} $config */
        $config = require base_path('config/sqlite-vector.php');

        return $config;
    }

    private function setPreloadedEnv(?string $flag): void
    {
        if ($flag === null) {
            putenv('SQLITE_VECTOR_PRELOADED');
            unset($_ENV['SQLITE_VECTOR_PRELOADED'], $_SERVER['SQLITE_VECTOR_PRELOADED']);

            return;
        }

        putenv("SQLITE_VECTOR_PRELOADED={$flag}");
        $_ENV['SQLITE_VECTOR_PRELOADED'] = $flag;
        $_SERVER['SQLITE_VECTOR_PRELOADED'] = $flag;
    }
}
