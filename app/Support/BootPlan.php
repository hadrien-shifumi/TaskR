<?php

namespace App\Support;

use App\Support\Supervisor\Role;

/**
 * What the container has to do before running its command, decided from the
 * environment and the command itself: which database to wait for, which
 * file to prepare, whether to migrate, and which processes the container
 * supervises. Pure — no container, no clock — so every decision is a unit
 * test away; docker/entrypoint.sh only executes it.
 */
final class BootPlan
{
    public const string DEFAULT_CONNECTION = 'sqlite';

    public const string DEFAULT_DATABASE = 'storage/database.sqlite';

    public const string ROLE_WEB = 'web';

    public const string ROLE_WORKER = 'worker';

    /**
     * Graceful-stop bound: the supervisor waits this many seconds for a
     * role to stop after SIGTERM before killing it. Below Docker's 10 s
     * default grace so the container always exits on its own terms.
     */
    public const int DEFAULT_STOP_TIMEOUT = 8;

    /** The queue worker's own job timeout, the framework's default. */
    public const int QUEUE_TIMEOUT = 60;

    /** The shipped retry_after of the database queue (config/queue.php). */
    public const int QUEUE_RETRY_AFTER = 90;

    /**
     * @param  list<Role>  $roles
     * @param  array<string, string>  $environment  Variables the entrypoint exports when the user left them unset
     */
    public function __construct(
        public readonly string $connection,
        public readonly ?string $waitsForDatabase,
        public readonly ?string $preparesDatabase,
        public readonly bool $runsMigrations,
        public readonly bool $supervises,
        public readonly array $roles,
        public readonly array $environment,
        public readonly ?string $webUrl,
        public readonly int $stopTimeout,
    ) {}

    /**
     * @param  array<string, mixed>  $environment  The process environment, as getenv() returns it
     * @param  list<string>  $command  The container command (image CMD, unless overridden)
     */
    public static function resolve(array $environment, array $command, string $basePath): self
    {
        $connection = self::variable($environment, 'DB_CONNECTION') ?? self::DEFAULT_CONNECTION;
        $isSqlite = $connection === self::DEFAULT_CONNECTION;
        $role = in_array('octane', $command, true) || str_contains(implode(' ', $command), 'octane') ? self::ROLE_WEB : self::ROLE_WORKER;
        $supervise = $isSqlite && $role === self::ROLE_WEB;

        $planEnvironment = [];
        $roles = [];
        $webUrl = null;

        if ($supervise) {
            $port = self::webPort($environment, $command);
            $webUrl = 'http://'.self::probeHost($environment, $command).":{$port}/up";

            $planEnvironment = self::mercureDefaults($environment, $port);

            $roles = [
                new Role(self::ROLE_WEB, $command, fatal: true, marker: 'octane'),
                new Role('queue', [PHP_BINARY, 'artisan', 'queue:work', '--sleep=3', '--tries=3', '--max-time=3600', '--timeout='.self::queueTimeout($environment)], marker: 'queue:work'),
                new Role('scheduler', [PHP_BINARY, 'artisan', 'schedule:work'], marker: 'schedule:work'),
            ];

            $runsMigrations = ! in_array(strtolower(self::variable($environment, 'RUN_MIGRATIONS') ?? 'true'), ['false', '0'], true);
        } else {
            // The split deployment's rule, unchanged: only the web role
            // migrates, and only when asked for explicitly.
            $runsMigrations = $role === self::ROLE_WEB && self::variable($environment, 'RUN_MIGRATIONS') === 'true';
        }

        $database = self::variable($environment, 'DB_DATABASE') ?? self::DEFAULT_DATABASE;

        if (! str_starts_with($database, '/') && ! str_starts_with($database, ':')) {
            $database = rtrim($basePath, '/').'/'.$database;
        }

        return new self(
            connection: $connection,
            waitsForDatabase: $isSqlite ? null : $connection,
            preparesDatabase: $isSqlite && ! str_starts_with($database, ':') ? $database : null,
            runsMigrations: $runsMigrations,
            supervises: $supervise,
            roles: $roles,
            environment: $planEnvironment,
            webUrl: $webUrl,
            stopTimeout: self::stopTimeout($environment),
        );
    }

    /**
     * Environment defaults for the embedded Mercure hub, applied only when
     * the user left the variable unset. They are defaults for the whole
     * container, never for the worker alone: the entrypoint caches the
     * configuration once for every process, and a variable handed to the
     * worker's process only would never reach it — the worker would then
     * publish through FrankenPHP's in-process hub, which refuses anything
     * not served by it. The price is the web process publishing over the
     * loopback like the worker does. The hub only accepts tokens whose
     * audience is the public URL the web process derives from APP_URL, and
     * a plain-HTTP public URL requires an unprefixed cookie name.
     *
     * @param  array<string, mixed>  $environment
     * @return array<string, string>
     */
    private static function mercureDefaults(array $environment, int $port): array
    {
        if (self::variable($environment, 'BROADCAST_CONNECTION') !== 'mercure') {
            return [];
        }

        $publicUrl = rtrim(self::variable($environment, 'APP_URL') ?? 'http://localhost', '/').'/.well-known/mercure';
        $defaults = [];

        if (self::variable($environment, 'MERCURE_URL') === null) {
            $defaults['MERCURE_URL'] = "http://127.0.0.1:{$port}/.well-known/mercure";
        }

        if (self::variable($environment, 'MERCURE_PUBLIC_URL') === null) {
            $defaults['MERCURE_PUBLIC_URL'] = $publicUrl;
        }

        $cookieScheme = parse_url($defaults['MERCURE_PUBLIC_URL'] ?? self::variable($environment, 'MERCURE_PUBLIC_URL') ?? $publicUrl, PHP_URL_SCHEME);

        if (self::variable($environment, 'MERCURE_COOKIE_NAME') === null && $cookieScheme === 'http') {
            $defaults['MERCURE_COOKIE_NAME'] = 'mercure_access_token';
        }

        return $defaults;
    }

    /**
     * Seconds the queue worker may spend on one job before the framework
     * kills it. Laravel's own default (60) unless the deployment shortened
     * retry_after below it: the queue hands a job over again retry_after
     * seconds after it was taken, so the worker must have given up before.
     * Never zero — the framework reads it as "no timeout at all".
     *
     * @param  array<string, mixed>  $environment
     */
    private static function queueTimeout(array $environment): int
    {
        $retryAfter = self::variable($environment, 'DB_QUEUE_RETRY_AFTER');

        $retryAfter = $retryAfter !== null && is_numeric($retryAfter) && $retryAfter >= 1 ? (int) $retryAfter : self::QUEUE_RETRY_AFTER;

        return max(1, min(self::QUEUE_TIMEOUT, $retryAfter - 1));
    }

    /**
     * The port Octane listens on, the way the framework resolves it: the
     * command's option first, then OCTANE_PORT, then 8000.
     *
     * @param  array<string, mixed>  $environment
     * @param  list<string>  $command
     */
    private static function webPort(array $environment, array $command): int
    {
        return (int) (self::commandOption($command, 'port') ?? self::variable($environment, 'OCTANE_PORT') ?? 8000);
    }

    /**
     * The host Octane binds to, as an address a health probe can reach:
     * wildcard binds are probed through the loopback.
     *
     * @param  array<string, mixed>  $environment
     * @param  list<string>  $command
     */
    private static function probeHost(array $environment, array $command): string
    {
        $host = self::commandOption($command, 'host') ?? self::variable($environment, 'OCTANE_HOST') ?? '127.0.0.1';

        return in_array($host, ['0.0.0.0', '::', '[::]'], true) ? '127.0.0.1' : $host;
    }

    /**
     * Value of a `--name=value` or `--name value` option of the command,
     * or null when absent.
     *
     * @param  list<string>  $command
     */
    private static function commandOption(array $command, string $name): ?string
    {
        foreach ($command as $index => $argument) {
            if (str_starts_with($argument, "--{$name}=")) {
                return substr($argument, strlen($name) + 3) ?: null;
            }

            if ($argument === "--{$name}") {
                return $command[$index + 1] ?? null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $environment
     */
    private static function stopTimeout(array $environment): int
    {
        $timeout = self::variable($environment, 'TASKR_STOP_TIMEOUT');

        return $timeout !== null && is_numeric($timeout) && $timeout > 0 ? (int) $timeout : self::DEFAULT_STOP_TIMEOUT;
    }

    /**
     * A variable's value, or null when absent or empty: an empty variable
     * means "unset" to the preflight, and means the same here.
     *
     * @param  array<string, mixed>  $environment
     */
    private static function variable(array $environment, string $key): ?string
    {
        $value = $environment[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
