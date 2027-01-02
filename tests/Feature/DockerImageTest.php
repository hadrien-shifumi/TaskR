<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The published Docker image's contract, frozen repo-level: what the
 * container refuses to start with, and what each role needs to come up
 * healthy. The Mercure preflight and the storage skeleton are executed for
 * real, under a POSIX shell; the rest pins the wiring between docker/,
 * Dockerfile and docker-compose.yml.
 */
class DockerImageTest extends TestCase
{
    /** @var list<string> The directories of the fake php commands, removed after each test. */
    private array $fakePhpDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->fakePhpDirectories as $directory) {
            File::deleteDirectory($directory);
        }

        parent::tearDown();
    }

    /**
     * Run the image's preflight with exactly the given environment.
     *
     * @param  array<string, string>  $environment
     */
    private function preflight(array $environment): Process
    {
        // Symfony merges the parent's environment into what it is given: the
        // variables under test are always set explicitly, so the developer's
        // own .env (loaded by Laravel with putenv()) can't leak in.
        $environment = $environment + ['MERCURE_JWT_SECRET' => '', 'PATH' => (string) getenv('PATH')];
        $process = new Process(['/bin/sh', base_path('docker/preflight.sh')], base_path(), $environment, null, 30);
        $process->run();

        return $process;
    }

    public function test_the_preflight_accepts_a_configuration_without_mercure(): void
    {
        // The bundled SQLite database is the default connection, so the
        // vector module check runs too: against the image's runtime.
        foreach ([[], ['BROADCAST_CONNECTION' => 'log'], ['BROADCAST_CONNECTION' => 'null']] as $environment) {
            $process = $this->preflight(['PATH' => $this->imageRuntimePath()] + $environment);
            $output = $process->getOutput().$process->getErrorOutput();

            $this->assertSame(0, $process->getExitCode(), json_encode($environment).': '.$output);
            $this->assertSame('', $output);
        }
    }

    public function test_the_preflight_refuses_mercure_without_a_secret(): void
    {
        // .env.example ships exactly this pair, ready to be copied: the hub
        // asked for, the secret left to fill in.
        foreach ([['BROADCAST_CONNECTION' => 'mercure'], ['BROADCAST_CONNECTION' => 'mercure', 'MERCURE_JWT_SECRET' => '']] as $environment) {
            $process = $this->preflight($environment);

            $this->assertSame(1, $process->getExitCode(), json_encode($environment));
            $this->assertStringContainsString('MERCURE_JWT_SECRET', $process->getErrorOutput());
            $this->assertStringContainsString('openssl rand -hex 32', $process->getErrorOutput());
        }
    }

    public function test_the_preflight_refuses_a_secret_too_short_to_sign_hs256_tokens(): void
    {
        // 32 bytes is the key size HS256 signs with: the framework's own floor.
        $tooShort = $this->preflight(['BROADCAST_CONNECTION' => 'mercure', 'MERCURE_JWT_SECRET' => str_repeat('a', 31)]);
        $this->assertSame(1, $tooShort->getExitCode());
        $this->assertStringContainsString('MERCURE_JWT_SECRET', $tooShort->getErrorOutput());
        $this->assertStringContainsString('openssl rand -hex 32', $tooShort->getErrorOutput());

        $shortestValid = $this->preflight(['BROADCAST_CONNECTION' => 'mercure', 'MERCURE_JWT_SECRET' => str_repeat('a', 32)]);
        $this->assertSame(0, $shortestValid->getExitCode(), $shortestValid->getErrorOutput());
    }

    public function test_the_preflight_refuses_a_secret_containing_whitespace(): void
    {
        // Split across the web and the worker roles, a secret holding
        // whitespace parses differently from one dotenv reader to the next.
        foreach ([' ', "\n", "\t"] as $whitespace) {
            $process = $this->preflight(['BROADCAST_CONNECTION' => 'mercure', 'MERCURE_JWT_SECRET' => str_repeat('a', 32).$whitespace.str_repeat('a', 31)]);

            $this->assertSame(1, $process->getExitCode(), json_encode($whitespace));
            $this->assertStringContainsString('MERCURE_JWT_SECRET', $process->getErrorOutput());
            $this->assertStringContainsString('openssl rand -hex 32', $process->getErrorOutput());
        }
    }

    public function test_the_preflight_accepts_the_documented_secret_format(): void
    {
        // `openssl rand -hex 32`: bare hex, 64 characters.
        $process = $this->preflight(['BROADCAST_CONNECTION' => 'mercure', 'MERCURE_JWT_SECRET' => bin2hex(random_bytes(32))]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * A php command whose module list is the given one, and which answers
     * (or not) the SQLite connection asking for vector_version() — the two
     * things the SQLite preflight asks of the runtime. Returns the directory
     * to prepend to PATH.
     *
     * @param  list<string>  $modules
     */
    private function fakePhp(array $modules, bool $answersVectorVersion = true): string
    {
        $directory = sys_get_temp_dir().'/taskr-fake-php-'.bin2hex(random_bytes(4));
        mkdir($directory, 0777, true);
        $this->fakePhpDirectories[] = $directory;

        $script = "#!/bin/sh\ncase \"\${1:-}\" in\n    -m)\n";
        foreach ($modules as $module) {
            $script .= '        echo '.escapeshellarg($module)."\n";
        }
        $script .= "        ;;\n";
        $script .= '    -r) exit '.($answersVectorVersion ? 0 : 255)." ;;\n";
        $script .= "    *) exit 2 ;;\nesac\n";
        file_put_contents($directory.'/php', $script);
        chmod($directory.'/php', 0755);

        return $directory;
    }

    /**
     * PATH with the image's runtime in front: pdo_sqlite, and the
     * sqlite_vector_auto module answering vector_version().
     */
    private function imageRuntimePath(): string
    {
        return $this->fakePhp(['pdo', 'sqlite3', 'pdo_sqlite', 'sqlite_vector_auto']).':'.getenv('PATH');
    }

    /**
     * A writable throwaway directory playing the parent of the SQLite file.
     */
    private function createDatabaseDirectory(): string
    {
        $directory = sys_get_temp_dir().'/taskr-sqlite-db-'.bin2hex(random_bytes(4));
        mkdir($directory, 0777, true);

        return $directory;
    }

    public function test_the_preflight_accepts_a_valid_sqlite_configuration(): void
    {
        $directory = $this->createDatabaseDirectory();

        try {
            foreach ([
                ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $directory.'/database.sqlite'],
                // The bundled database is the default connection: absent
                // variable and empty variable behave the same.
                ['DB_DATABASE' => $directory.'/database.sqlite'],
                // The module loaded: the shipped default, no noise.
                ['DB_DATABASE' => $directory.'/database.sqlite', 'SQLITE_VECTOR_PRELOADED' => '1'],
                // The downloaded-binary mode is no longer the preflight's
                // business: set, empty or unreadable, SQLITE_VECTOR_BINARY
                // draws no noise.
                ['DB_DATABASE' => $directory.'/database.sqlite', 'SQLITE_VECTOR_BINARY' => $directory.'/missing-vector.so'],
                ['DB_DATABASE' => $directory.'/database.sqlite', 'SQLITE_VECTOR_BINARY' => ''],
            ] as $environment) {
                $process = $this->preflight(['PATH' => $this->imageRuntimePath()] + $environment);
                $output = $process->getOutput().$process->getErrorOutput();

                $this->assertSame(0, $process->getExitCode(), json_encode($environment).': '.$output);
                $this->assertSame('', $output);
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_preflight_refuses_sqlite_when_the_database_directory_is_missing(): void
    {
        $database = sys_get_temp_dir().'/taskr-missing-dir-'.bin2hex(random_bytes(4)).'/database.sqlite';

        $process = $this->preflight(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('TaskR cannot start', $process->getErrorOutput());
        $this->assertStringContainsString(dirname($database), $process->getErrorOutput());
    }

    public function test_the_preflight_refuses_sqlite_when_the_database_directory_is_not_writable(): void
    {
        $directory = $this->createDatabaseDirectory();
        chmod($directory, 0555);

        try {
            $process = $this->preflight(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $directory.'/database.sqlite']);

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('TaskR cannot start', $process->getErrorOutput());
            $this->assertStringContainsString($directory, $process->getErrorOutput());
        } finally {
            chmod($directory, 0755);
            File::deleteDirectory($directory);
        }
    }

    public function test_the_preflight_refuses_sqlite_without_the_pdo_sqlite_extension(): void
    {
        $directory = $this->createDatabaseDirectory();

        try {
            $environment = [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $directory.'/database.sqlite',
                'PATH' => $this->fakePhp(['pdo', 'sqlite3', 'pdo_pgsql', 'sqlite_vector_auto']).':'.getenv('PATH'),
            ];
            $process = $this->preflight($environment);

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('TaskR cannot start', $process->getErrorOutput());
            $this->assertStringContainsString('pdo_sqlite', $process->getErrorOutput());
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_preflight_warns_but_starts_when_the_vector_module_is_missing(): void
    {
        $directory = $this->createDatabaseDirectory();

        try {
            $process = $this->preflight([
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $directory.'/database.sqlite',
                'PATH' => $this->fakePhp(['pdo', 'sqlite3', 'pdo_sqlite']).':'.getenv('PATH'),
            ]);

            // Degraded, not dead: semantic search falls back to PHP.
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
            $this->assertStringContainsString('TaskR warning', $process->getErrorOutput());
            $this->assertStringContainsString('sqlite_vector_auto', $process->getErrorOutput());
            $this->assertStringContainsString('falls back to PHP', $process->getErrorOutput());
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_preflight_warns_but_starts_when_a_sqlite_connection_does_not_answer_vector_version(): void
    {
        // Listed by php -m, but the engine does not answer on a real
        // connection: the second half of the check catches it.
        $directory = $this->createDatabaseDirectory();

        try {
            $process = $this->preflight([
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $directory.'/database.sqlite',
                'PATH' => $this->fakePhp(['pdo', 'sqlite3', 'pdo_sqlite', 'sqlite_vector_auto'], answersVectorVersion: false).':'.getenv('PATH'),
            ]);

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
            $this->assertStringContainsString('TaskR warning', $process->getErrorOutput());
            $this->assertStringContainsString('vector_version()', $process->getErrorOutput());
            $this->assertStringContainsString('falls back to PHP', $process->getErrorOutput());
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_vector_probe_the_preflight_runs_reaches_a_real_sqlite_connection(): void
    {
        // The fake php above answers the probe without reading its code:
        // this runs the code for real, with the developer's own PHP. Without
        // the module, the connection has no such function; with it, the
        // probe succeeds. Anything else — a syntax error, a misspelt class —
        // is a bug in the probe.
        $this->assertSame(
            1,
            preg_match("/php -r '([^']+)'/", (string) file_get_contents(base_path('docker/preflight.sh')), $matches),
            'The preflight no longer probes a SQLite connection with php -r.'
        );

        $process = new Process([(new ExecutableFinder)->find('php', 'php'), '-r', $matches[1]]);
        $process->run();

        if ($process->getExitCode() !== 0) {
            $output = $process->getOutput().$process->getErrorOutput();

            $this->assertStringContainsString('no such function: vector_version', $output);
        }
    }

    public function test_the_preflight_skips_the_sqlite_checks_on_postgresql(): void
    {
        // pgvector ranks on PostgreSQL: no SQLite extension, directory or
        // vector module is looked at, whatever the variables say.
        $process = $this->preflight([
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => sys_get_temp_dir().'/taskr-missing-pgsql-dir-'.bin2hex(random_bytes(4)).'/database.sqlite',
            'SQLITE_VECTOR_PRELOADED' => '1',
            'SQLITE_VECTOR_BINARY' => sys_get_temp_dir().'/taskr-missing-vector.so',
            'PATH' => $this->fakePhp([]).':'.getenv('PATH'),
        ]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getOutput().$process->getErrorOutput());
    }

    public function test_the_dockerfile_compiles_the_sqlite_vector_auto_module_into_the_image(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        // The module's own sources are build inputs: they are in the
        // repository, and nothing keeps docker/ out of the build context.
        $this->assertFileExists(base_path('docker/sqlite-vector-auto/sqlite_vector_auto.c'));
        $this->assertStringContainsString('COPY docker/sqlite-vector-auto/ /opt/sqlite-vector-auto/', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/^docker(\/|\s|$)/m', (string) file_get_contents(base_path('.dockerignore')));

        // The engine's sources: pinned release, never a floating tag, and the
        // archive's checksum is verified — a mismatched or regenerated
        // archive aborts the build (sha256sum -c) instead of shipping
        // unreviewed code. Both are build arguments, overridable but
        // defaulted.
        $this->assertStringContainsString('ARG SQLITE_VECTOR_VERSION=1.2.0', $dockerfile);
        $this->assertStringContainsString('archive/refs/tags/${SQLITE_VECTOR_VERSION}.tar.gz', $dockerfile);
        $this->assertStringContainsString(
            'ARG SQLITE_VECTOR_SRC_SHA256=f752b8571b6e8261d5d2ef40ec2e27bdfcb22b7d03220985e510728e712aedb4',
            $dockerfile
        );
        $this->assertMatchesRegularExpression(
            '/echo "\$\{SQLITE_VECTOR_SRC_SHA256\}  \/tmp\/[^\s|]+\.tar\.gz" \| sha256sum -c -/',
            $dockerfile
        );
        $this->assertDoesNotMatchRegularExpression('/releases\/(latest|download)/', $dockerfile);

        // Compiled in a stage of its own: the engine as a static archive by
        // upstream's own rules, then the PHP module against it.
        foreach (['build-libsqlite-vector.sh', 'phpize', '--with-sqlite-vector-src=', 'make -j', 'strip --strip-unneeded modules/sqlite_vector_auto.so'] as $step) {
            $this->assertStringContainsString($step, $dockerfile);
        }

        // The runtime stage receives the module alone, into the PHP build's
        // own extension directory, and enables it: the ini entry loads the
        // module in every PHP process — FrankenPHP's workers, the queue
        // worker, the scheduler, artisan.
        $this->assertMatchesRegularExpression('/COPY --from=\S+ \S+\/modules\/sqlite_vector_auto\.so /', $dockerfile);
        $this->assertStringContainsString('"$(php-config --extension-dir)/"', $dockerfile);
        $this->assertStringContainsString('docker-php-ext-enable sqlite_vector_auto', $dockerfile);

        // The application's "preloaded engine" mode is on by default: the
        // image sets the exact variable its configuration reads, and a
        // deployment can override it from its .env.
        $this->assertStringContainsString('ENV SQLITE_VECTOR_PRELOADED=1', $dockerfile);

        // No downloaded binary is left in the image: the release's vector.so
        // is what FrankenPHP's workers refuse to load, and nothing in the
        // application looks for it by default any more.
        $this->assertStringNotContainsString('vector.so', $dockerfile);
        $this->assertStringNotContainsString('SQLITE_VECTOR_BINARY', $dockerfile);

        // The SQLite engine is guaranteed even if the base image drops it:
        // declared in the install-php-extensions run, before the layers
        // that copy the application in.
        $extensions = strpos($dockerfile, 'install-php-extensions');
        $this->assertNotFalse($extensions);
        $this->assertNotFalse(strpos($dockerfile, 'pdo_sqlite', $extensions));
        $this->assertLessThan(
            (int) strpos($dockerfile, 'COPY --from=vendor'),
            (int) $extensions
        );
    }

    public function test_the_module_is_compiled_on_the_target_platform_while_the_pure_stages_stay_on_the_builder_s(): void
    {
        $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

        // The module is a native binary, built against the runtime's own
        // PHP: its stage runs on the target platform. The vendor tree and
        // the frontend assets carry no architecture and stay on the
        // builder's — `npm ci` under QEMU hung the arm64 release twice
        // (v0.5.0's runs).
        $this->assertStringContainsString('FROM dunglas/frankenphp:1.13-php8.5 AS sqlite_vector_auto', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/FROM --platform=\$BUILDPLATFORM \S+ AS sqlite_vector_auto/', $dockerfile);
        $this->assertStringContainsString('FROM --platform=$BUILDPLATFORM composer:2 AS vendor', $dockerfile);
        $this->assertStringContainsString('FROM --platform=$BUILDPLATFORM node:22-alpine AS assets', $dockerfile);

        // The runtime and the compiling stage share the base image: the
        // module must match the PHP build it is loaded into (ZTS, API
        // number, architecture).
        $this->assertStringContainsString('FROM dunglas/frankenphp:1.13-php8.5 AS app', $dockerfile);
    }

    public function test_the_entrypoint_runs_the_preflight_before_touching_storage_or_the_database(): void
    {
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

        // First thing after landing in the app: nothing chowns, plans, waits
        // or migrates before an unusable configuration is reported.
        $preflight = strpos($entrypoint, '/usr/local/bin/preflight.sh');
        $this->assertNotFalse($preflight);

        foreach (['chown', 'taskr:boot-plan', 'Waiting for database', 'migrate', 'taskr:supervise'] as $later) {
            $this->assertNotFalse(strpos($entrypoint, $later), "The entrypoint no longer mentions: {$later}");
            $this->assertLessThan(strpos($entrypoint, $later), $preflight, "The preflight must run before: {$later}");
        }

        // The application decides, the script executes: the boot plan comes
        // before every command it decides of (comments aside).
        $plan = strpos($entrypoint, 'artisan taskr:boot-plan --');
        $this->assertNotFalse($plan);

        foreach (['taskr:prepare-database "$PREPARE_DATABASE"', 'db:monitor --databases=', 'artisan migrate --force', 'artisan config:cache', 'artisan taskr:supervise --'] as $later) {
            $this->assertNotFalse(strpos($entrypoint, $later), "The entrypoint no longer runs: {$later}");
            $this->assertLessThan(strpos($entrypoint, $later), $plan, "The boot plan must come before: {$later}");
        }

        // And the image ships the script the entrypoint calls.
        $this->assertStringContainsString('docker/preflight.sh', file_get_contents(base_path('Dockerfile')));
    }

    public function test_the_entrypoint_creates_the_storage_skeleton_on_a_bare_volume(): void
    {
        // The entrypoint runs under POSIX sh (dash in the image), which has no
        // brace expansion: a storage volume that starts out empty must still
        // get Laravel's skeleton, or the boot aborts at view:cache with
        // "View path not found".
        $lines = file(base_path('docker/entrypoint.sh'), FILE_IGNORE_NEW_LINES);
        $start = array_search(true, array_map(fn (string $line) => str_starts_with($line, 'mkdir -p '), $lines), true);
        $this->assertNotFalse($start, 'The entrypoint no longer creates the storage skeleton.');

        $command = '';
        for ($index = $start; isset($lines[$index]); $index++) {
            $command .= rtrim($lines[$index], '\\').' ';
            if (! str_ends_with(rtrim($lines[$index]), '\\')) {
                break;
            }
        }

        $directory = sys_get_temp_dir().'/taskr-skeleton-'.bin2hex(random_bytes(4));
        mkdir($directory);

        try {
            // macOS ships bash as /bin/sh, which does expand braces: dash
            // when it is installed, to run what the image runs.
            $shell = (new ExecutableFinder)->find('dash', '/bin/sh');
            (new Process([$shell, '-c', 'cd "$1" && eval "$2"', 'sh', $directory, $command], $directory, null, null, 30))->mustRun();

            foreach ([
                'storage/framework/cache/data',
                'storage/framework/sessions',
                'storage/framework/testing',
                'storage/framework/views',
                'storage/logs',
                'storage/app/private',
                'bootstrap/cache',
            ] as $path) {
                $this->assertDirectoryExists($directory.'/'.$path);
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_example_env_starts_the_single_sqlite_container(): void
    {
        // The quick start copies .env.example as is: the SQLite default needs
        // no compose profile — one container runs every role — and an active
        // database profile would start a postgres the app does not use.
        $example = file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^DB_CONNECTION=sqlite\b/m', $example);
        $this->assertDoesNotMatchRegularExpression('/^COMPOSE_PROFILES=/m', $example);
    }

    public function test_the_sources_carry_the_license_they_declare(): void
    {
        // composer.json declares MIT: the license text ships with the sources
        // and the release workflow states it on the image.
        $this->assertSame('MIT', json_decode((string) file_get_contents(base_path('composer.json')), true)['license'] ?? null);

        $this->assertFileExists(base_path('LICENSE'));
        $license = (string) file_get_contents(base_path('LICENSE'));
        $this->assertStringContainsString('MIT License', $license);
        $this->assertStringContainsString('Copyright (c) 2026 Shifumi', $license);

        $release = (string) file_get_contents(base_path('.github/workflows/release.yml'));
        $this->assertStringContainsString('org.opencontainers.image.licenses=MIT', $release);
        // Left alone, the vendor label is inherited from the base image —
        // FrankenPHP's author, not TaskR's.
        $this->assertStringContainsString('org.opencontainers.image.vendor=Shifumi', $release);
    }

    public function test_the_worker_healthcheck_does_not_depend_on_a_tool_missing_from_the_image(): void
    {
        // The FrankenPHP base image ships no procps: `pgrep -f` answered
        // "not found", which left the worker unhealthy forever. The command
        // is what matters — comments may still name the tool.
        $compose = file_get_contents(base_path('docker-compose.yml'));

        $this->assertDoesNotMatchRegularExpression('/test:\s*\[[^\]]*pgrep/', $compose);
        $this->assertMatchesRegularExpression('/worker:.*?healthcheck:/s', $compose);
    }
}
