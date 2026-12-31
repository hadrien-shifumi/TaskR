<?php

namespace App\Support\Supervisor;

/**
 * A child started by ProcOpenLauncher: its stdout and stderr are pipes
 * drained without blocking, and its output is handed out as complete lines
 * (a line cut across two writes is joined, the last one without a newline
 * is flushed at EOF).
 */
final class ProcOpenChild implements ChildProcess
{
    private string $stdoutBuffer = '';

    private string $stderrBuffer = '';

    /** @var resource */
    private $process;

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    public function __construct($process, private array $pipes, private readonly int $pid)
    {
        $this->process = $process;

        foreach ([1, 2] as $index) {
            stream_set_blocking($pipes[$index], false);
        }
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function signal(int $signal): void
    {
        // A process that already ended is not an error: the next reap
        // collects it.
        @posix_kill($this->pid, $signal);
    }

    public function drainOutput(): array
    {
        $lines = [];

        foreach ([1 => 'stdout', 2 => 'stderr'] as $index => $stream) {
            if (! isset($this->pipes[$index])) {
                continue;
            }

            // Everything available, not one chunk: a chatty child must
            // never block on a pipe left full.
            while ((($chunk = fread($this->pipes[$index], 65536)) !== false) && $chunk !== '') {
                $this->{$stream.'Buffer'} .= $chunk;
            }

            $ended = feof($this->pipes[$index]);

            while (($newline = strpos($this->{$stream.'Buffer'}, "\n")) !== false) {
                $line = rtrim(substr($this->{$stream.'Buffer'}, 0, $newline), "\r");
                $this->{$stream.'Buffer'} = substr($this->{$stream.'Buffer'}, $newline + 1);

                $this->record($lines, $stream, $line);
            }

            if ($ended && $this->{$stream.'Buffer'} !== '') {
                $this->record($lines, $stream, rtrim($this->{$stream.'Buffer'}, "\r"));
                $this->{$stream.'Buffer'} = '';
            }
        }

        return $lines;
    }

    public function close(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $this->pipes = [];

        if (is_resource($this->process)) {
            // The process is already reaped: this only releases the handle.
            proc_close($this->process);
        }
    }

    /**
     * @param  list<array{stream: string, line: string}>  $lines
     */
    private function record(array &$lines, string $stream, string $line): void
    {
        if ($line !== '') {
            $lines[] = ['stream' => $stream, 'line' => $line];
        }
    }
}
