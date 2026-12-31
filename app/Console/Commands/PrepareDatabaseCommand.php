<?php

namespace App\Console\Commands;

use App\Support\SqliteDatabaseFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * The entrypoint's SQLite step: the file the boot plan names exists before
 * the migrations run. A refusal stops the container with a plain message,
 * the way the preflight does.
 */
#[Signature('taskr:prepare-database {database : The SQLite database file to prepare}')]
#[Description('Create the SQLite database file if it is missing (the entrypoint runs it before the migrations)')]
class PrepareDatabaseCommand extends Command
{
    /** @var bool */
    protected $hidden = true;

    public function handle(): int
    {
        /** @var string $database */
        $database = $this->argument('database');

        try {
            SqliteDatabaseFile::prepare($database);
        } catch (RuntimeException $exception) {
            $this->error('TaskR cannot start: '.$exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
