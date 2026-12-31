<?php

namespace App\Console\Commands;

use App\Support\BootPlan;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prints the container's boot decisions for docker/entrypoint.sh: one
 * KEY=value per line, the four fixed keys always present so the shell never
 * parses an unset variable, plus one EXPORT_<NAME> per environment default.
 * The container command follows `--` (its own options belong to it).
 */
#[Signature('taskr:boot-plan {container-command* : The container command, after --}')]
#[Description('Print the container boot decisions for the entrypoint (KEY=value lines)')]
class BootPlanCommand extends Command
{
    /** @var bool */
    protected $hidden = true;

    /**
     * @return array<string, mixed>
     */
    private function environment(): array
    {
        return array_map('strval', getenv());
    }

    public function handle(): int
    {
        /** @var list<string> $command */
        $command = $this->argument('container-command');

        $plan = BootPlan::resolve($this->environment(), $command, $this->laravel->basePath());

        $lines = [
            'WAIT_FOR_DATABASE='.$plan->waitsForDatabase,
            'PREPARE_DATABASE='.$plan->preparesDatabase,
            'RUN_MIGRATIONS='.(int) $plan->runsMigrations,
            'SUPERVISE='.(int) $plan->supervises,
        ];

        foreach ($plan->environment as $name => $value) {
            $lines[] = "EXPORT_{$name}={$value}";
        }

        $this->output->write(implode("\n", $lines)."\n");

        return self::SUCCESS;
    }
}
