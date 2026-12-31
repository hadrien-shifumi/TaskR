<?php

namespace App\Support\Supervisor;

/**
 * Whether the web server answers an HTTP request — the one proof that it
 * serves, beyond being alive.
 */
interface WebProbe
{
    public function responds(string $url): bool;
}
