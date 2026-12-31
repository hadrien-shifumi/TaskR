<?php

namespace App\Console\Commands;

use App\Support\Supervisor\HttpWebProbe;
use App\Support\Supervisor\PidFiles;
use App\Support\Supervisor\SupervisorHealth;
use App\Support\Supervisor\SupervisorState;
use App\Support\Supervisor\SystemProcessProbe;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The container's health, as the Compose healthcheck runs it: one line per
 * role and for the web server's answer, exit 0 when all is well. Needs
 * nothing the image does not ship — no procps, no curl.
 */
#[Signature('taskr:health')]
#[Description('Report the health of the supervised roles (single-container deployment)')]
class HealthCommand extends Command
{
    /** @var bool */
    protected $hidden = true;

    public function handle(): int
    {
        $directory = storage_path(SuperviseCommand::RUN_DIRECTORY);
        $state = (new SupervisorState($directory))->read();

        if ($state === null) {
            $this->line('taskr:supervise is not running here');

            return self::FAILURE;
        }

        $status = (new SupervisorHealth(new PidFiles($directory), new SystemProcessProbe, new HttpWebProbe, $state['roles'], $state['webUrl']))->check();

        foreach ($status['report'] as $line) {
            $this->line($line);
        }

        return $status['healthy'] ? self::SUCCESS : self::FAILURE;
    }
}
