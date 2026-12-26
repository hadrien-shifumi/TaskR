<?php

namespace Tests\Feature\Knowledge;

use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Knowledge\Vectors\VectorStoreManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Resolution matrix for VectorStoreManager.
 *
 * Covers the driver x capability matrix on the SQLite test connection:
 * auto with and without vec0, missing tables or columns, incompatible
 * dimensions, explicit drivers (valid and invalid), and unknown configuration.
 *
 * D3 of the epic: "auto" must only pick sqlite-vec when the extension, the
 * table, its columns and the dimension are usable — not merely when the
 * extension loads.
 *
 * The PostgreSQL cells (auto → pgvector, explicit pgvector on pgsql) are
 * covered by composer test:pgsql, which runs the suite against a real
 * PostgreSQL server.
 *
 * No RefreshDatabase here: the manager only probes the connection (driver
 * name, vec_version(), sqlite_master, pragma_table_info) and never touches
 * application tables.
 * The vec0 virtual table is created and dropped per test by the trait.
 *
 * The VectorStoreServiceProvider loads vec0 on every fresh SQLite connection
 * when SQLITE_VEC_EXTENSION points at a real binary. "Extension absent" is
 * simulated by pointing the path at a nonexistent file and purging the
 * connection, so the provider's ConnectionEstablished listener re-resolves
 * without loading anything.
 */
class VectorStoreManagerTest extends TestCase
{
    use InteractsWithVec0;

    private VectorStoreManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = new VectorStoreManager;
    }

    protected function tearDown(): void
    {
        $this->dropVec0Table();

        parent::tearDown();
    }

    /**
     * Simulate a runtime where the vec0 binary is absent: point the extension
     * path at a nonexistent file and force a fresh connection so the
     * provider's ConnectionEstablished listener skips the load.
     */
    private function simulateExtensionAbsent(): void
    {
        config()->set('knowledge.vectors.sqlite_vec.extension', '/nonexistent/vec0.so');
        DB::purge();
    }

    // ── auto on SQLite ────────────────────────────────────────────────────

    public function test_auto_on_sqlite_without_extension_falls_back_to_php(): void
    {
        $this->simulateExtensionAbsent();
        config()->set('knowledge.vectors.driver', 'auto');

        $store = $this->manager->store();

        $this->assertInstanceOf(PhpVectorStore::class, $store);
    }

    public function test_auto_on_sqlite_with_extension_and_table_selects_sqlite_vec(): void
    {
        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);
        config()->set('knowledge.vectors.driver', 'auto');

        $store = $this->manager->store();

        $this->assertInstanceOf(SqliteVecStore::class, $store);
    }

    public function test_auto_on_sqlite_with_extension_but_missing_table_falls_back_to_php(): void
    {
        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);
        $this->dropVec0Table();

        config()->set('knowledge.vectors.driver', 'auto');
        $log = Log::spy();

        $store = $this->manager->store();

        $this->assertInstanceOf(
            PhpVectorStore::class,
            $store,
            'auto selected sqlite-vec although the vec0 table is absent — D3 requires a PHP fallback.',
        );
        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains(strtolower($message), 'falling back')
                && str_contains(strtolower($context['reason'] ?? ''), 'table'),
        );
    }

    public function test_auto_on_sqlite_with_incompatible_dimension_falls_back_to_php(): void
    {
        config()->set('knowledge.embeddings.dimensions', 1024);
        $this->provisionVec0(3);
        config()->set('knowledge.vectors.driver', 'auto');
        $log = Log::spy();

        $store = $this->manager->store();

        $this->assertInstanceOf(
            PhpVectorStore::class,
            $store,
            'auto selected sqlite-vec although the vec0 dimension (3) differs from the configured one (1024).',
        );
        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains(strtolower($message), 'falling back')
                && str_contains(strtolower($context['reason'] ?? ''), 'dimension'),
        );
    }

    public function test_auto_on_sqlite_with_a_missing_required_column_falls_back_to_php(): void
    {
        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);
        $this->dropVec0Table();
        DB::statement(
            'CREATE VIRTUAL TABLE vec_knowledge_pages USING vec0(
                page_id text primary key,
                embedding float[3] distance_metric=cosine
            )'
        );
        config()->set('knowledge.vectors.driver', 'auto');
        $log = Log::spy();

        $store = $this->manager->store();

        $this->assertInstanceOf(PhpVectorStore::class, $store);
        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains(strtolower($message), 'falling back')
                && str_contains(strtolower($context['reason'] ?? ''), 'workspace_id'),
        );
    }

    // ── explicit drivers ──────────────────────────────────────────────────

    public function test_explicit_php_driver_resolves_on_sqlite(): void
    {
        config()->set('knowledge.vectors.driver', 'php');

        $this->assertInstanceOf(PhpVectorStore::class, $this->manager->store());
    }

    public function test_explicit_sqlite_vec_driver_resolves_when_fully_provisioned(): void
    {
        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);
        config()->set('knowledge.vectors.driver', 'sqlite-vec');

        $this->assertInstanceOf(SqliteVecStore::class, $this->manager->store());
    }

    public function test_explicit_sqlite_vec_driver_fails_loudly_without_extension(): void
    {
        $this->simulateExtensionAbsent();
        config()->set('knowledge.vectors.driver', 'sqlite-vec');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/vec0 extension is not loadable/');

        $this->manager->store();
    }

    public function test_explicit_sqlite_vec_driver_explains_how_to_correct_a_missing_table(): void
    {
        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);
        $this->dropVec0Table();
        config()->set('knowledge.vectors.driver', 'sqlite-vec');

        try {
            $this->manager->store();
            $this->fail('Expected the missing vec0 table to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('php artisan migrate', $exception->getMessage());
            $this->assertStringContainsString('KNOWLEDGE_VECTOR_DRIVER=php', $exception->getMessage());
        }
    }

    public function test_explicit_sqlite_vec_driver_explains_how_to_correct_a_dimension_mismatch(): void
    {
        config()->set('knowledge.embeddings.dimensions', 1024);
        $this->provisionVec0(3);
        config()->set('knowledge.vectors.driver', 'sqlite-vec');

        try {
            $this->manager->store();
            $this->fail('Expected the incompatible vec0 dimension to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('KNOWLEDGE_EMBEDDINGS_DIMENSIONS', $exception->getMessage());
            $this->assertStringContainsString('KNOWLEDGE_VECTOR_DRIVER=php', $exception->getMessage());
        }
    }

    public function test_explicit_pgvector_driver_fails_loudly_on_sqlite(): void
    {
        config()->set('knowledge.vectors.driver', 'pgvector');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/requires DB_CONNECTION=pgsql/');

        $this->manager->store();
    }

    public function test_unknown_driver_fails_loudly(): void
    {
        config()->set('knowledge.vectors.driver', 'annoy');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/is invalid/');

        $this->manager->store();
    }

    // ── capability probe ──────────────────────────────────────────────────

    public function test_sqlite_vec_available_is_false_without_extension(): void
    {
        $this->simulateExtensionAbsent();

        $this->assertFalse($this->manager->sqliteVecAvailable());
    }

    public function test_sqlite_vec_available_is_true_once_fully_provisioned(): void
    {
        config()->set('knowledge.embeddings.dimensions', 3);
        $this->provisionVec0(3);

        $this->assertTrue($this->manager->sqliteVecAvailable());
    }
}
