<?php

namespace App\Support\Supervisor;

/**
 * One file per supervised role, holding the PID of its running process —
 * what the health command reads. A role between two runs has no file: it is
 * not running, and the health check says so.
 */
final class PidFiles
{
    public function __construct(private readonly string $directory) {}

    public function write(string $role, int $pid): void
    {
        if (! is_dir($this->directory)) {
            mkdir($this->directory, 0775, true);
        }

        file_put_contents($this->path($role), $pid."\n");
    }

    public function remove(string $role): void
    {
        $path = $this->path($role);

        if (file_exists($path)) {
            unlink($path);
        }
    }

    /**
     * The recorded PID, or null when the file is missing or unreadable.
     */
    public function read(string $role): ?int
    {
        $path = $this->path($role);

        if (! is_file($path)) {
            return null;
        }

        $content = trim((string) file_get_contents($path));

        return preg_match('/^[1-9]\d*$/', $content) === 1 ? (int) $content : null;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function path(string $role): string
    {
        return rtrim($this->directory, '/').'/'.$role.'.pid';
    }
}
