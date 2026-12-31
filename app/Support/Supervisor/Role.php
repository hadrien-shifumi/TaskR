<?php

namespace App\Support\Supervisor;

/**
 * One process the container supervisor runs: the command it starts, whether
 * its death ends the container, the environment variables added to the
 * container's own (defaults the user may override), and the fragment of its
 * command line that identifies it in the process table.
 */
final class Role
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function __construct(
        public readonly string $name,
        public readonly array $command,
        public readonly bool $fatal = false,
        public readonly array $environment = [],
        public readonly string $marker = '',
    ) {}
}
