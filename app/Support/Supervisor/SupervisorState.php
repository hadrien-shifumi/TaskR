<?php

namespace App\Support\Supervisor;

/**
 * What a running supervisor leaves for the health command next to its pid
 * files: the roles it runs and where the web server answers. Written once
 * at the start of a run, read by every health check.
 */
final class SupervisorState
{
    private const string FILE = 'state.json';

    public function __construct(private readonly string $directory) {}

    /**
     * @param  list<Role>  $roles
     */
    public function write(array $roles, string $webUrl): void
    {
        if (! is_dir($this->directory)) {
            mkdir($this->directory, 0775, true);
        }

        $markers = [];

        foreach ($roles as $role) {
            $markers[$role->name] = $role->marker;
        }

        file_put_contents($this->path(), json_encode(['webUrl' => $webUrl, 'roles' => $markers], JSON_THROW_ON_ERROR));
    }

    /**
     * Null when no supervisor wrote its state here: the container does not
     * run taskr:supervise (the split deployment, or a bare command).
     *
     * @return array{webUrl: string, roles: array<string, string>}|null
     */
    public function read(): ?array
    {
        if (! is_file($this->path())) {
            return null;
        }

        $state = json_decode((string) file_get_contents($this->path()), true);

        if (! is_array($state) || ! is_string($state['webUrl'] ?? null) || ! is_array($state['roles'] ?? null)) {
            return null;
        }

        $roles = [];

        foreach ($state['roles'] as $role => $marker) {
            if (is_string($role) && is_string($marker)) {
                $roles[$role] = $marker;
            }
        }

        return ['webUrl' => $state['webUrl'], 'roles' => $roles];
    }

    private function path(): string
    {
        return rtrim($this->directory, '/').'/'.self::FILE;
    }
}
