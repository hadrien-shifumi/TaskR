<?php

use App\Support\BootPlan;
use App\Support\Supervisor\Role;

/**
 * The container's command as the image ships it (Dockerfile CMD).
 *
 * @return list<string>
 */
function bootPlanWebCommand(): array
{
    return ['php', 'artisan', 'octane:frankenphp', '--host=0.0.0.0', '--port=8080'];
}

/**
 * @param  array<string, string>  $environment
 * @param  list<string>  $command
 */
function bootPlan(array $environment = [], array $command = ['php', 'artisan', 'queue:work', '--sleep=3'], string $basePath = '/app'): BootPlan
{
    return BootPlan::resolve($environment, $command, $basePath);
}

describe('boot plan', function () {
    test('the bundled sqlite database is the default when the connection is absent or empty', function () {
        // The preflight already treats an absent and an empty variable the
        // same: the plan must not open a second opinion.
        foreach ([[], ['DB_CONNECTION' => ''], ['DB_CONNECTION' => 'sqlite']] as $environment) {
            $plan = bootPlan($environment, bootPlanWebCommand());

            expect($plan->connection)->toBe('sqlite')
                ->and($plan->waitsForDatabase)->toBeNull()
                ->and($plan->preparesDatabase)->toBe('/app/storage/database.sqlite')
                ->and($plan->runsMigrations)->toBeTrue()
                ->and($plan->supervises)->toBeTrue()
                ->and(array_map(fn (Role $role) => $role->name, $plan->roles))->toBe(['web', 'queue', 'scheduler']);
        }
    });

    test('the supervised web role runs the container command', function () {
        $plan = bootPlan([], bootPlanWebCommand());

        expect($plan->roles[0]->command)->toBe(bootPlanWebCommand())
            ->and($plan->roles[0]->fatal)->toBeTrue()
            ->and($plan->roles[0]->environment)->toBe([]);

        foreach (['queue' => [PHP_BINARY, 'artisan', 'queue:work', '--sleep=3', '--tries=3', '--max-time=3600', '--timeout=60'], 'scheduler' => [PHP_BINARY, 'artisan', 'schedule:work']] as $name => $command) {
            $role = collect($plan->roles)->firstWhere('name', $name);

            expect($role->command)->toBe($command)
                ->and($role->fatal)->toBeFalse();
        }
    });

    test('a postgresql connection keeps the split roles and waits for the database', function () {
        foreach ([bootPlanWebCommand(), ['php', 'artisan', 'queue:work']] as $command) {
            $plan = bootPlan(['DB_CONNECTION' => 'pgsql'], $command);

            expect($plan->connection)->toBe('pgsql')
                ->and($plan->waitsForDatabase)->toBe('pgsql')
                ->and($plan->preparesDatabase)->toBeNull()
                ->and($plan->supervises)->toBeFalse()
                ->and($plan->roles)->toBe([])
                ->and($plan->environment)->toBe([]);
        }
    });

    test('the wait targets the configured connection', function () {
        expect(bootPlan(['DB_CONNECTION' => 'mysql'])->waitsForDatabase)->toBe('mysql')
            ->and(bootPlan(['DB_CONNECTION' => 'pgsql'], bootPlanWebCommand())->runsMigrations)->toBeFalse()
            ->and(bootPlan(['DB_CONNECTION' => 'pgsql', 'RUN_MIGRATIONS' => 'true'], bootPlanWebCommand())->runsMigrations)->toBeTrue();
    });

    test('only the web role migrates on postgresql', function () {
        // Unchanged rule of the split deployment: the worker never migrates.
        expect(bootPlan(['DB_CONNECTION' => 'pgsql', 'RUN_MIGRATIONS' => 'true'])->runsMigrations)->toBeFalse();
    });

    test('sqlite runs the migrations by default unless declined', function () {
        expect(bootPlan(['RUN_MIGRATIONS' => 'false'], bootPlanWebCommand())->runsMigrations)->toBeFalse()
            ->and(bootPlan(['RUN_MIGRATIONS' => 'False'], bootPlanWebCommand())->runsMigrations)->toBeFalse()
            ->and(bootPlan(['RUN_MIGRATIONS' => 'true'], bootPlanWebCommand())->runsMigrations)->toBeTrue();
    });

    test('a non web command is not supervised on sqlite either', function () {
        // Someone running the worker on its own (the split deployment
        // pattern) gets a plain exec, as on PostgreSQL.
        $plan = bootPlan([], ['php', 'artisan', 'queue:work']);

        expect($plan->supervises)->toBeFalse()
            ->and($plan->roles)->toBe([])
            ->and($plan->preparesDatabase)->toBe('/app/storage/database.sqlite')
            ->and($plan->runsMigrations)->toBeFalse()
            ->and($plan->waitsForDatabase)->toBeNull();
    });

    test('the database file follows DB_DATABASE', function () {
        expect(bootPlan(['DB_DATABASE' => '/data/taskr.sqlite'])->preparesDatabase)->toBe('/data/taskr.sqlite')
            ->and(bootPlan(['DB_DATABASE' => 'storage/other.sqlite'])->preparesDatabase)->toBe('/app/storage/other.sqlite')
            ->and(bootPlan(['DB_DATABASE' => ''])->preparesDatabase)->toBe('/app/storage/database.sqlite');
    });

    test('the web url is derived from the command then the environment', function () {
        expect(bootPlan([], bootPlanWebCommand())->webUrl)->toBe('http://127.0.0.1:8080/up')
            ->and(bootPlan([], ['php', 'artisan', 'octane:frankenphp', '--port', '9000'])->webUrl)->toBe('http://127.0.0.1:9000/up')
            ->and(bootPlan([], ['php', 'artisan', 'octane:frankenphp', '--host=127.0.0.1', '--port=9000'])->webUrl)->toBe('http://127.0.0.1:9000/up')
            ->and(bootPlan(['OCTANE_PORT' => '8081'], ['php', 'artisan', 'octane:frankenphp'])->webUrl)->toBe('http://127.0.0.1:8081/up')
            ->and(bootPlan([], ['php', 'artisan', 'octane:frankenphp'])->webUrl)->toBe('http://127.0.0.1:8000/up')
            ->and(bootPlan(['DB_CONNECTION' => 'pgsql'])->webUrl)->toBeNull();
    });
});

describe('boot plan mercure defaults', function () {
    test('the embedded worker publishes to the hub of its own container', function () {
        $plan = bootPlan(['BROADCAST_CONNECTION' => 'mercure', 'APP_URL' => 'http://localhost:8080'], bootPlanWebCommand());

        // Defaults for the whole container, not for the worker alone: the
        // entrypoint caches the configuration once, and a variable handed
        // to the worker's process only never reaches it. The hub only
        // accepts tokens whose audience is the public one the web process
        // derives from APP_URL: the worker needs both addresses. The web
        // process pays the price of publishing over the loopback.
        expect($plan->environment)->toEqual([
            'MERCURE_URL' => 'http://127.0.0.1:8080/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => 'http://localhost:8080/.well-known/mercure',
            'MERCURE_COOKIE_NAME' => 'mercure_access_token',
        ])->and($plan->roles[0]->environment)->toBe([])
            ->and(collect($plan->roles)->firstWhere('name', 'queue')->environment)->toBe([])
            ->and(collect($plan->roles)->firstWhere('name', 'scheduler')->environment)->toBe([]);
    });

    test('plain http gets a public url and an unprefixed cookie name', function () {
        $plan = bootPlan(['BROADCAST_CONNECTION' => 'mercure', 'APP_URL' => 'http://localhost:8080/'], bootPlanWebCommand());

        expect($plan->environment)->toBe([
            'MERCURE_URL' => 'http://127.0.0.1:8080/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => 'http://localhost:8080/.well-known/mercure',
            'MERCURE_COOKIE_NAME' => 'mercure_access_token',
        ]);
    });

    test('https keeps the secure cookie name', function () {
        $plan = bootPlan(['BROADCAST_CONNECTION' => 'mercure', 'APP_URL' => 'https://taskr.example.com'], bootPlanWebCommand());

        expect($plan->environment)->toBe([
            'MERCURE_URL' => 'http://127.0.0.1:8080/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => 'https://taskr.example.com/.well-known/mercure',
        ]);
    });

    test('the user values win', function () {
        $plan = bootPlan([
            'BROADCAST_CONNECTION' => 'mercure',
            'APP_URL' => 'http://localhost:8080',
            'MERCURE_URL' => 'http://hub:8080/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => 'https://mercure.example.com/.well-known/mercure',
            'MERCURE_COOKIE_NAME' => 'custom_cookie',
        ], bootPlanWebCommand());

        expect($plan->environment)->toBe([])
            ->and(collect($plan->roles)->firstWhere('name', 'queue')->environment)->toBe([]);
    });

    test('nothing is defaulted without the hub or outside the supervised mode', function () {
        expect(bootPlan(['APP_URL' => 'http://localhost:8080'], bootPlanWebCommand())->environment)->toBe([])
            ->and(bootPlan(['BROADCAST_CONNECTION' => 'log', 'APP_URL' => 'http://localhost:8080'], bootPlanWebCommand())->environment)->toBe([])
            ->and(bootPlan(['DB_CONNECTION' => 'pgsql', 'BROADCAST_CONNECTION' => 'mercure', 'APP_URL' => 'http://localhost:8080'], bootPlanWebCommand())->environment)->toBe([]);
    });

    test('app url falls back to localhost when unset', function () {
        $plan = bootPlan(['BROADCAST_CONNECTION' => 'mercure'], bootPlanWebCommand());

        expect($plan->environment['MERCURE_PUBLIC_URL'] ?? null)->toBe('http://localhost/.well-known/mercure');
    });

    test('the hub address follows the port octane listens on', function () {
        // The same resolution as the web url: the command's option first,
        // then OCTANE_PORT.
        expect(bootPlan(['BROADCAST_CONNECTION' => 'mercure'], ['php', 'artisan', 'octane:frankenphp', '--port=9000'])->environment['MERCURE_URL'] ?? null)->toBe('http://127.0.0.1:9000/.well-known/mercure')
            ->and(bootPlan(['BROADCAST_CONNECTION' => 'mercure', 'OCTANE_PORT' => '9000'], ['php', 'artisan', 'octane:frankenphp'])->environment['MERCURE_URL'] ?? null)->toBe('http://127.0.0.1:9000/.well-known/mercure');
    });
});

describe('boot plan queue worker', function () {
    test('the worker stops a job before the queue hands it over again', function () {
        // --timeout must stay below retry_after: a job interrupted at the
        // timeout only becomes visible to another worker after that delay.
        // 60 s is Laravel's own default and the shipped retry_after is 90 s.
        $timeout = fn (array $environment) => (int) preg_replace('/.*--timeout=(\d+).*/s', '$1', implode(' ', collect(bootPlan($environment, bootPlanWebCommand())->roles)->firstWhere('name', 'queue')->command));

        expect($timeout([]))->toBe(60)
            ->and($timeout(['DB_QUEUE_RETRY_AFTER' => '30']))->toBe(29)
            ->and($timeout(['DB_QUEUE_RETRY_AFTER' => '300']))->toBe(60)
            // One second is the smallest delay the framework honours: zero
            // would mean "no timeout at all".
            ->and($timeout(['DB_QUEUE_RETRY_AFTER' => '1']))->toBe(1)
            ->and($timeout(['DB_QUEUE_RETRY_AFTER' => 'garbage']))->toBe(60);
    });
});
