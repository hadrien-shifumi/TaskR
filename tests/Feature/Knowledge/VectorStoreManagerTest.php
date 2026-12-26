<?php

namespace Tests\Feature\Knowledge;

use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\SqliteVecStore;
use App\Knowledge\Vectors\VectorStoreManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

/**
 * Resolution matrix for VectorStoreManager.
 *
 * T1 of the Knowledge SQLite epic. Covers every cell of the driver x
 * capability matrix on the SQLite test connection: auto with and without
 * vec0, auto with the table absent or at an incompatible dimension, explicit
 * drivers (valid and invalid), and unknown configuration.
 *
 * D3 of the epic: "auto" must only pick sqlite-vec when the extension, the
 * table and the dimension are usable — not merely when the extension loads.
 * The table-absent and dimension-mismatch cells below are RED against the
 * PR #4 scaffold, which probes vec_version() alone.
 *
 * The PostgreSQL cells (auto → pgvector, explicit pgvector on pgsql) are
 * covered by composer test:pgsql, which runs the suite against a real
 * PostgreSQL server.
 *
 * No RefreshDatabase here: the manager only probes the connection (driver
 * name, vec_version(), sqlite_master) and never touches application tables.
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

        // D3 target: auto must check the table exists, not only vec_version().
        // RED against the PR #4 scaffold, which resolves sqlite-vec here.
        $store = $this->manager->store();

        $this->assertInstanceOf(
            PhpVectorStore::class,
            $store,
            'auto selected sqlite-vec although the vec0 table is absent — D3 requires a PHP fallback.',
        );
    }

    public function test_auto_on_sqlite_with_incompatible_dimension_falls_back_to_php(): void
    {
        // The table is created at dimension 3 but the instance expects 1024:
        // an instance that changed KNOWLEDGE_EMBEDDINGS_DIMENSIONS without
        // rebuilding the index.
        config()->set('knowledge.embeddings.dimensions', 1024);
        $this->provisionVec0(3);
        config()->set('knowledge.vectors.driver', 'auto');

        // D3 target: auto must compare the table dimension with the configured
        // one. RED against the PR #4 scaffold, which never inspects dimensions.
        $store = $this->manager->store();

        $this->assertInstanceOf(
            PhpVectorStore::class,
            $store,
            'auto selected sqlite-vec although the vec0 dimension (3) differs from the configured one (1024).',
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

    public function test_sqlite_vec_available_is_true_once_extension_is_loaded(): void
    {
        $this->provisionVec0(3);

        $this->assertTrue($this->manager->sqliteVecAvailable());
    }
}
