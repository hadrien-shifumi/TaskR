<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\PostgresTestDatabase;
use Tests\TestCase;

class PostgresTestDatabaseTest extends TestCase
{
    private const SETTINGS = [
        'host' => 'db.internal',
        'port' => '6543',
        'username' => 'alice',
        'password' => 's3cr#t"e',
    ];

    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            if (is_dir($path)) {
                rmdir($path);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }

        $this->temporaryPaths = [];

        parent::tearDown();
    }

    #[Test]
    public function test_name_is_prefixed_and_unique(): void
    {
        $first = PostgresTestDatabase::name();

        $this->assertMatchesRegularExpression('/^taskr_test_[0-9a-f]{12}$/', $first);
        $this->assertNotSame($first, PostgresTestDatabase::name());
    }

    #[Test]
    public function test_connection_settings_come_from_the_env_file(): void
    {
        $envFile = $this->temporaryFile(<<<'ENV'
        DB_HOST=db.internal
        DB_PORT=5433
        DB_USERNAME=alice
        DB_PASSWORD='s3cr#t"e'
        ENV);

        $this->assertSame([
            'host' => 'db.internal',
            'port' => '5433',
            'username' => 'alice',
            'password' => 's3cr#t"e',
        ], PostgresTestDatabase::connectionSettings($envFile, []));
    }

    #[Test]
    public function test_connection_settings_prefer_an_exported_variable_over_the_env_file(): void
    {
        $envFile = $this->temporaryFile("DB_PORT=5433\nDB_USERNAME=alice\n");

        $settings = PostgresTestDatabase::connectionSettings($envFile, ['DB_PORT' => '6543']);

        $this->assertSame('6543', $settings['port']);
        $this->assertSame('alice', $settings['username']);
    }

    #[Test]
    public function test_connection_settings_fall_back_to_the_framework_defaults_without_an_env_file(): void
    {
        $this->assertSame([
            'host' => '127.0.0.1',
            'port' => '5432',
            'username' => '',
            'password' => '',
        ], PostgresTestDatabase::connectionSettings(sys_get_temp_dir().'/taskr-no-env-file', []));
    }

    #[Test]
    public function test_environment_points_the_tests_at_the_sandbox_database(): void
    {
        $environment = PostgresTestDatabase::environment(['PATH' => '/usr/bin'], self::SETTINGS, 'taskr_test_abc');

        $this->assertSame('/usr/bin', $environment['PATH']);
        $this->assertSame('pgsql', $environment['DB_CONNECTION']);
        $this->assertSame('taskr_test_abc', $environment['DB_DATABASE']);
        $this->assertSame('db.internal', $environment['DB_HOST']);
        $this->assertSame('6543', $environment['DB_PORT']);
        $this->assertSame('alice', $environment['DB_USERNAME']);
        $this->assertSame('s3cr#t"e', $environment['DB_PASSWORD']);
    }

    #[Test]
    public function test_environment_neutralizes_an_exported_database_url(): void
    {
        $environment = PostgresTestDatabase::environment(
            ['DB_URL' => 'pgsql://postgres:secret@127.0.0.1:5433/taskr'],
            self::SETTINGS,
            'taskr_test_abc',
        );

        // A URL exported in the shell would win over DB_DATABASE.
        $this->assertSame('', $environment['DB_URL']);
    }

    #[Test]
    public function test_run_refuses_to_start_with_a_cached_configuration(): void
    {
        // A cached configuration ignores the environment: the tests would
        // read the real database from it.
        $projectRoot = sys_get_temp_dir().'/taskr-pgsql-'.bin2hex(random_bytes(4));
        mkdir($projectRoot.'/bootstrap/cache', 0777, true);
        touch($projectRoot.'/bootstrap/cache/config.php');
        $this->temporaryPaths = [
            $projectRoot.'/bootstrap/cache/config.php',
            $projectRoot.'/bootstrap/cache',
            $projectRoot.'/bootstrap',
            $projectRoot,
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('config:clear');

        (new PostgresTestDatabase)->run([], $projectRoot);
    }

    private function temporaryFile(string $contents): string
    {
        $path = sys_get_temp_dir().'/taskr-env-'.bin2hex(random_bytes(4));
        file_put_contents($path, $contents);
        $this->temporaryPaths[] = $path;

        return $path;
    }
}
