<?php

namespace App\Console\Commands;

use App\Support\BootPlan;
use App\Support\Supervisor\ConsoleSupervisorLog;
use App\Support\Supervisor\PidFiles;
use App\Support\Supervisor\ProcOpenLauncher;
use App\Support\Supervisor\RestartPolicy;
use App\Support\Supervisor\Supervisor;
use App\Support\Supervisor\SupervisorState;
use App\Support\Supervisor\SystemClock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * The single-container deployment's process main: runs the web server, the
 * queue worker and the scheduler under the supervisor, and ends the
 * container when the supervisor does — with its exit code. The entrypoint
 * execs into it once the migrations and the caches are done, so this
 * process is PID 1 and the one `docker stop` signals.
 *
 * On PostgreSQL nothing is supervised: web and worker stay two containers,
 * and the command refuses to run.
 */
#[Signature('taskr:supervise {container-command* : The container command, after --}')]
#[Description('Run the web server, the queue worker and the scheduler under the supervisor (single-container deployment)')]
class SuperviseCommand extends Command
{
    /** Under storage_path(): pid files and state, next to the data they describe. */
    public const string RUN_DIRECTORY = 'framework/supervisor';

    /** @var bool */
    protected $hidden = true;

    public function handle(): int
    {
        /** @var list<string> $command */
        $command = $this->argument('container-command');

        $plan = BootPlan::resolve(array_map('strval', getenv()), $command, $this->laravel->basePath());

        if (! $plan->supervises || $plan->webUrl === null) {
            $this->error('taskr:supervise runs the single-container deployment only (Octane on the SQLite connection). On a split deployment, run the container command directly.');

            return self::FAILURE;
        }

        $directory = storage_path(self::RUN_DIRECTORY);
        $pidFiles = new PidFiles($directory);

        // A hard kill leaves the previous run's files behind: no health
        // check may read one of them as a running role.
        foreach ($plan->roles as $role) {
            $pidFiles->remove($role->name);
        }

        (new SupervisorState($directory))->write($plan->roles, $plan->webUrl);

        $supervisor = new Supervisor(
            $plan->roles,
            new ProcOpenLauncher,
            new SystemClock,
            new RestartPolicy,
            new ConsoleSupervisorLog,
            $pidFiles,
            $plan->stopTimeout,
        );

        // PID 1 is special to the kernel: an unhandled stop signal is
        // ignored, not fatal. The handlers go up before the loop starts;
        // they only record the request, the loop acts on it at its next tick.
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $supervisor->requestStop('SIGTERM'));
        pcntl_signal(SIGINT, fn () => $supervisor->requestStop('SIGINT'));

        try {
            return $supervisor->run();
        } catch (RuntimeException $exception) {
            $this->error('[taskr:supervise] '.$exception->getMessage());

            return self::FAILURE;
        }
    }
}
