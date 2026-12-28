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

        parent::tearDown();
    }

    public function test_sqlite_vector_mode_is_opt_in(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.driver', 'sqlite');
        config()->set('sqlite-vector.extension_path', null);

        $this->assertFalse(SqliteVectorMode::enabled());
        $this->assertSame('array', (new KnowledgePage)->getCasts()['embedding']);
    }

    public function test_configured_sqlite_vector_mode_uses_the_package_cast(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.driver', 'sqlite');
        config()->set('sqlite-vector.extension_path', '/tmp/vector.so');

        $this->assertTrue(SqliteVectorMode::enabled());
        $this->assertSame(AsVector::class, (new KnowledgePage)->getCasts()['embedding']);
    }

    public function test_sqlite_vector_mode_is_not_enabled_for_postgresql(): void
    {
        config()->set('database.default', 'pgsql');
        config()->set('database.connections.pgsql.driver', 'pgsql');
        config()->set('sqlite-vector.extension_path', '/tmp/vector.so');

        $this->assertFalse(SqliteVectorMode::enabled());
        $this->assertSame('array', (new KnowledgePage)->getCasts()['embedding']);
    }
}
