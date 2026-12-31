<?php

use App\Support\Supervisor\PidFiles;
use App\Support\Supervisor\ProcessProbe;
use App\Support\Supervisor\SupervisorHealth;
use App\Support\Supervisor\WebProbe;

class HealthFakeProbe implements ProcessProbe
{
    /** @param  array<int, string>  $alive  pid => the command line it runs */
    public function __construct(private array $alive) {}

    public function exists(int $pid): bool
    {
        return array_key_exists($pid, $this->alive);
    }

    public function commandLine(int $pid): ?string
    {
        return $this->alive[$pid] ?? null;
    }
}

class HealthFakeWebProbe implements WebProbe
{
    public function __construct(private readonly bool $answers) {}

    public function responds(string $url): bool
    {
        return $this->answers;
    }
}

/**
 * The health check's inputs: the pid files of a running supervisor, and
 * what the probes would answer.
 *
 * @param  array<string, int|string|null>  $pids  role => pid file content (null: no file)
 * @param  array<int, string>  $alive
 */
function supervisorHealth(array $pids, array $alive, bool $webAnswers = true): SupervisorHealth
{
    $pidFiles = new PidFiles(sys_get_temp_dir().'/taskr-health-'.bin2hex(random_bytes(4)));
    mkdir($pidFiles->directory(), 0775, true);

    foreach ($pids as $role => $pid) {
        if ($pid !== null) {
            file_put_contents($pidFiles->path($role), $pid."\n");
        }
    }

    return new SupervisorHealth($pidFiles, new HealthFakeProbe($alive), new HealthFakeWebProbe($webAnswers), [
        'web' => 'octane',
        'queue' => 'queue:work',
        'scheduler' => 'schedule:work',
    ], 'http://127.0.0.1:8080/up');
}

describe('supervisor health', function () {
    test('every role running and the web answering is healthy', function () {
        $status = supervisorHealth(['web' => 11, 'queue' => 12, 'scheduler' => 13], [
            11 => 'php artisan octane:frankenphp --host=0.0.0.0 --port=8080',
            12 => 'php artisan queue:work --sleep=3',
            13 => 'php artisan schedule:work',
        ])->check();

        expect($status['healthy'])->toBeTrue()
            ->and($status['report'])->toBe(['web running', 'queue running', 'scheduler running', 'web answering']);
    });

    test('a dead process makes the container unhealthy and the report names its role', function () {
        $status = supervisorHealth(['web' => 11, 'queue' => 12, 'scheduler' => 13], [
            11 => 'php artisan octane:frankenphp',
            13 => 'php artisan schedule:work',
        ])->check();

        expect($status['healthy'])->toBeFalse()
            ->and($status['report'])->toContain('queue not running (pid 12 ended)')
            ->and($status['report'])->toContain('web running');
    });

    test('a corrupted pid file makes the container unhealthy', function () {
        $status = supervisorHealth(['web' => 11, 'queue' => 'not a pid', 'scheduler' => 13], [
            11 => 'php artisan octane:frankenphp',
            13 => 'php artisan schedule:work',
        ])->check();

        expect($status['healthy'])->toBeFalse()
            ->and($status['report'])->toContain('queue not running (pid file unreadable)');
    });

    test('a missing pid file makes the container unhealthy', function () {
        // A role between two runs has no file: the container is not healthy
        // until the supervisor brought it back.
        $status = supervisorHealth(['web' => 11, 'queue' => null, 'scheduler' => 13], [
            11 => 'php artisan octane:frankenphp',
            13 => 'php artisan schedule:work',
        ])->check();

        expect($status['healthy'])->toBeFalse()
            ->and($status['report'])->toContain('queue not running (no pid file)');
    });

    test('a pid reused by a process that is not the role makes the container unhealthy', function () {
        // After a restart, the stale file of a role may point at the pid
        // another role got: liveness alone would call it healthy.
        $status = supervisorHealth(['web' => 11, 'queue' => 11, 'scheduler' => 13], [
            11 => 'php artisan octane:frankenphp',
            13 => 'php artisan schedule:work',
        ])->check();

        expect($status['healthy'])->toBeFalse()
            ->and($status['report'])->toContain('queue not running (pid 11 is not queue:work)');
    });

    test('a web that does not answer makes the container unhealthy', function () {
        $status = supervisorHealth(['web' => 11, 'queue' => 12, 'scheduler' => 13], [
            11 => 'php artisan octane:frankenphp',
            12 => 'php artisan queue:work',
            13 => 'php artisan schedule:work',
        ], webAnswers: false)->check();

        expect($status['healthy'])->toBeFalse()
            ->and($status['report'])->toContain('web not answering at http://127.0.0.1:8080/up');
    });
});
