<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * The entrypoint's SQLite step between the boot plan and the migrations:
 * the file the plan names exists, or the container stops with a plain
 * message before anything touches the database.
 */
class PrepareDatabaseCommandTest extends TestCase
{
    public function test_the_command_creates_the_file_the_plan_names(): void
    {
        $directory = sys_get_temp_dir().'/taskr-prepare-'.bin2hex(random_bytes(4));
        mkdir($directory, 0775, true);
        $output = new BufferedOutput;

        try {
            $exitCode = Artisan::call('taskr:prepare-database', ['database' => $directory.'/database.sqlite'], $output);

            $this->assertSame(0, $exitCode, $output->fetch());
            $this->assertFileExists($directory.'/database.sqlite');
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_command_refuses_a_missing_directory_with_a_plain_message(): void
    {
        $missing = sys_get_temp_dir().'/taskr-prepare-missing-'.bin2hex(random_bytes(4));
        $output = new BufferedOutput;

        $exitCode = Artisan::call('taskr:prepare-database', ['database' => $missing.'/database.sqlite'], $output);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('TaskR cannot start', $output->fetch());
        $this->assertDirectoryDoesNotExist($missing);
    }
}
