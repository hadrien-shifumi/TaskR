<?php

namespace Tests\Feature\Knowledge;

use App\Knowledge\Vectors\PhpVectorStore;
use App\Knowledge\Vectors\VectorStoreManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Knowledge\Concerns\InteractsWithVec0;
use Tests\TestCase;

class VecKnowledgePagesMigrationTest extends TestCase
{
    use InteractsWithVec0;

    private const CONNECTION = 'vec_test';
    private const MIGRATION = '2026_12_27_000000_create_vec_knowledge_pages_table';

    private Migrator $migrator;
    private string $databasePath;
    private string $extensionPath;
    private string $previousDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extensionPath = $this->vec0ExtensionPath();
        $path = tempnam(sys_get_temp_dir(), 'taskr-vec-');
        if ($path === false) {
            $this->fail('Could not create the temporary SQLite database.');
        }
        $this->databasePath = $path;
        $this->previousDefaultConnection = DB::getDefaultConnection();

        config()->set('database.connections.'.self::CONNECTION, [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        config()->set('knowledge.embeddings.dimensions', 3);

        $this->migrator = app(Migrator::class);
        $this->migrator->setConnection(self::CONNECTION);

        Schema::create('migrations', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });
    }

    protected function tearDown(): void
    {
        $this->dropVec0Table();
        DB::purge(self::CONNECTION);
        $this->migrator->setConnection($this->previousDefaultConnection);

        if (is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    private function simulateExtensionAbsent(): void
    {
        config()->set('knowledge.vectors.sqlite_vec.extension', '/nonexistent/vec0.so');
        DB::purge(self::CONNECTION);
    }

    private function restoreExtension(): void
    {
        config()->set('knowledge.vectors.sqlite_vec.extension', $this->extensionPath);
        DB::purge(self::CONNECTION);
    }

    private function migrationPath(): string
    {
        return database_path('migrations/'.self::MIGRATION.'.php');
    }

    private function runMigration(): void
    {
        $this->migrator->run([$this->migrationPath()]);
    }

    private function rollbackMigration(): void
    {
        $this->migrator->rollback([$this->migrationPath()]);
    }

    private function migrationIsLogged(): bool
    {
        return DB::table('migrations')->where('migration', self::MIGRATION)->exists();
    }

    public function test_new_install_creates_and_rolls_back_a_usable_index(): void
    {
        $this->restoreExtension();

        $this->runMigration();

        $this->assertTrue($this->vec0TableExists());
        $this->assertTrue($this->migrationIsLogged());
        $this->assertTrue((new VectorStoreManager)->sqliteVecAvailable());

        $this->rollbackMigration();

        $this->assertFalse($this->vec0TableExists());
        $this->assertFalse($this->migrationIsLogged());
    }

    public function test_migration_is_not_logged_without_extension_and_reruns_after_it_is_added(): void
    {
        $this->simulateExtensionAbsent();

        $this->runMigration();

        $this->assertFalse($this->vec0TableExists());
        $this->assertFalse($this->migrationIsLogged());

        $this->restoreExtension();
        $this->runMigration();

        $this->assertTrue($this->vec0TableExists());
        $this->assertTrue($this->migrationIsLogged());
        $this->assertTrue((new VectorStoreManager)->sqliteVecAvailable());
    }

    public function test_auto_falls_back_to_php_when_the_extension_is_removed(): void
    {
        $this->restoreExtension();
        $this->runMigration();
        $this->simulateExtensionAbsent();
        config()->set('knowledge.vectors.driver', 'auto');
        $log = Log::spy();

        $store = (new VectorStoreManager)->store();

        $this->assertInstanceOf(PhpVectorStore::class, $store);
        $this->assertTrue($this->vec0TableExists());
        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => str_contains(strtolower($message), 'falling back')
                && str_contains(strtolower($context['reason'] ?? ''), 'extension'),
        );
    }

    public function test_rollback_does_not_hide_an_index_left_without_its_extension(): void
    {
        $this->restoreExtension();
        $this->runMigration();
        $this->simulateExtensionAbsent();

        $exception = null;
        try {
            $this->rollbackMigration();
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        $this->assertNotNull($exception, 'Expected the rollback to require the vec0 extension.');
        $this->assertStringContainsString('extension', strtolower($exception->getMessage()));
        $this->assertTrue($this->vec0TableExists());
        $this->assertTrue($this->migrationIsLogged());
    }
}
